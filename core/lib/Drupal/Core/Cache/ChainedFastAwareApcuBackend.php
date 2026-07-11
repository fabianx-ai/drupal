<?php

namespace Drupal\Core\Cache;

use Drupal\Component\Assertion\Inspector;

/**
 * Stores cache items in APCu, minimizing writes to shared memory.
 *
 * This backend behaves like \Drupal\Core\Cache\ApcuBackend, but splits every
 * cache item into up to three APCu entries:
 * - The payload entry, holding the cache item as stored by ApcuBackend.
 * - A created timestamp entry, holding the timestamp of the last set() call
 *   for the cache ID as an integer (milliseconds).
 * - An update lock entry, holding an integer generation counter.
 *
 * Unlike apcu_store(), which acquires a write lock on the shared memory
 * segment, apcu_cas() only needs a read lock. Because the created timestamp
 * and update lock entries are integers, they can be updated with apcu_cas().
 * When set() is called with data that matches the stored payload, only the
 * created timestamp entry is updated, so the payload is written once and is
 * not written again for as long as the data does not change. When the data
 * did change, the update lock elects a single writer under contention, so
 * concurrent set() calls for the same cache ID pay for one write, not many.
 *
 * This matters for \Drupal\Core\Cache\ChainedFastBackend, which outdates all
 * fast backend items of a bin on every write to the bin. Each item is then
 * written to the fast backend again, usually with unchanged data, by every
 * process that gets a request before the item was refreshed. With this
 * backend, that write stampede degrades to compare-and-swap calls on
 * integers.
 *
 * @ingroup cache
 */
class ChainedFastAwareApcuBackend extends ApcuBackend implements RefreshableCacheBackendInterface {

  /**
   * APCu key suffix for the entry holding an item's created timestamp.
   */
  protected const CREATED_SUFFIX = ':apcu_created_time';

  /**
   * APCu key suffix for the entry holding an item's update lock.
   */
  protected const LOCK_SUFFIX = ':apcu_update_lock';

  /**
   * {@inheritdoc}
   */
  public function get($cid, $allow_invalid = FALSE) {
    $cids = [$cid];
    $cache = $this->getMultiple($cids, $allow_invalid);
    return $cache[$cid] ?? FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function getMultiple(&$cids, $allow_invalid = FALSE) {
    // Translate the requested cache item IDs to APCu keys. Also fetch the
    // created timestamp and lock generation entries; the created timestamp
    // is authoritative when it exists, and both raw values are attached to
    // the returned items so a later set() call can pass such an item back
    // in without fetching the stored payload again. The lock entry is
    // load-bearing on reads: a payload is only trusted as fresh when the
    // generation stamped into it by its writer matches the current counter
    // (see the TLA+ model in the revalidation-watermarks paper repository;
    // without this check a stalled writer's late store can be vouched for
    // by a newer writer's watermark).
    $map = [];
    $fetch_keys = [];
    foreach ($cids as $cid) {
      $key = $this->getApcuKey($cid);
      $map[$key] = $cid;
      $fetch_keys[] = $key;
      $fetch_keys[] = $key . static::CREATED_SUFFIX;
      $fetch_keys[] = $key . static::LOCK_SUFFIX;
    }

    $result = apcu_fetch($fetch_keys);
    $cache = [];
    if ($result) {
      // Before checking the validity of each item individually, register the
      // cache tags for all returned cache items for preloading, this allows
      // the cache tag service to optimize cache tag lookups.
      if ($this->checksumProvider instanceof CacheTagsChecksumPreloadInterface) {
        $tags_for_preload = [];
        foreach ($map as $key => $cid) {
          if (isset($result[$key]->tags) && $result[$key]->tags) {
            $tags_for_preload[] = explode(' ', $result[$key]->tags);
          }
        }
        $this->checksumProvider->registerCacheTagsForPreload(array_merge(...$tags_for_preload));
      }
      foreach ($map as $key => $cid) {
        if (!isset($result[$key])) {
          continue;
        }
        $item = $this->prepareItem($result[$key], $allow_invalid);
        if (!$item) {
          continue;
        }
        // The created timestamp entry is refreshed by set() without
        // rewriting the payload, so it takes precedence over the created
        // timestamp embedded in the payload. Ignore the entry when a cache
        // ID collision replaced it with something else than an integer.
        $created = $result[$key . static::CREATED_SUFFIX] ?? NULL;
        $lock = $result[$key . static::LOCK_SUFFIX] ?? NULL;
        $item->apcu_created = is_int($created) ? $created : NULL;
        $item->apcu_lock = is_int($lock) ? $lock : NULL;
        if (($item->apcu_generation ?? NULL) !== $item->apcu_lock
          || $item->apcu_lock === NULL) {
          // The payload was not written by the current lock generation: a
          // stalled writer's store landed after a newer generation
          // completed, the payload predates this backend, or the lock cell
          // is unusable. Report the item as maximally stale so layered
          // consumers refetch it; the next write restores the match.
          $item->created = 0;
        }
        elseif ($item->apcu_created !== NULL) {
          $item->created = $item->apcu_created / 1000;
        }
        $cache[$cid] = $item;
      }
    }
    unset($result);

    $cids = array_diff($cids, array_keys($cache));
    return $cache;
  }

  /**
   * {@inheritdoc}
   */
  public function set($cid, $data, $expire = CacheBackendInterface::CACHE_PERMANENT, array $tags = [], ?object $item = NULL): void {
    assert(Inspector::assertAllStrings($tags), 'Cache tags must be strings.');
    $tags = array_unique($tags);

    $key = $this->getApcuKey($cid);
    $created_key = $key . static::CREATED_SUFFIX;
    $lock_key = $key . static::LOCK_SUFFIX;

    $created_ms = (int) round(microtime(TRUE) * 1000);

    if ($item !== NULL && property_exists($item, 'apcu_created') && $item->cid === $cid) {
      // A cache item previously returned by getMultiple() was passed in, so
      // the stored payload does not have to be fetched again. If any of the
      // entries changed since the item was fetched, the compare-and-swap
      // calls below fail and leave the concurrent write in place.
      $payload_exists = TRUE;
      $stored_data = $item->data;
      $stored_expire = $item->expire;
      $stored_tags = implode(' ', $item->tags);
      $stored_checksum = $item->checksum;
      $stored_generation = $item->apcu_generation ?? NULL;
      $old_created = $item->apcu_created;
      $old_lock = $item->apcu_lock ?? NULL;
    }
    else {
      $result = apcu_fetch([$key, $created_key, $lock_key]);
      $stored = $result[$key] ?? NULL;
      $payload_exists = is_object($stored);
      $stored_data = $payload_exists ? $stored->data : NULL;
      $stored_expire = $payload_exists ? $stored->expire : NULL;
      $stored_tags = $payload_exists ? $stored->tags : NULL;
      $stored_checksum = $payload_exists ? $stored->checksum : NULL;
      $stored_generation = $payload_exists ? ($stored->apcu_generation ?? NULL) : NULL;
      $old_created = $result[$created_key] ?? NULL;
      $old_lock = $result[$lock_key] ?? NULL;
    }

    // If the stored payload would not change AND was written by the current
    // lock generation, only refresh the created timestamp entry, without
    // acquiring a write lock on the shared memory segment and without
    // blocking concurrent readers. The generation condition keeps a
    // generation-mismatched payload (which readers refuse as stale, see
    // getMultiple()) from being refreshed forever without ever becoming
    // trusted again: it takes the slow path below and is rewritten with the
    // current generation instead.
    if ($payload_exists
      && $stored_generation !== NULL
      && $stored_generation === $old_lock
      && $stored_expire == $expire
      && $stored_tags === implode(' ', $tags)
      && $this->checksumProvider->isValid($stored_checksum, $tags)
      && $stored_data === $data) {
      $this->updateCreatedTimestamp($created_key, $old_created, $created_ms);
      return;
    }

    // The payload needs to be written. Elect a single writer by advancing
    // the lock generation counter with an atomic compare-and-swap, so that
    // concurrent set() calls for the same cache ID do not all pay for the
    // write-locked apcu_store() call.
    if ($old_lock === NULL) {
      // Initialize the lock entry. If another process beats us to it, the
      // counter starts at 0 either way, so the compare-and-swap below still
      // elects exactly one writer.
      apcu_add($lock_key, 0);
      $old_lock = 0;
    }
    if (!is_int($old_lock)) {
      // A cache ID collision replaced the lock entry with something else
      // than an integer, so the lock cannot be used for this cache ID.
      // Fall back to writing the payload directly; without a usable lock
      // cell readers cannot verify the generation, so they will keep
      // treating this cache ID as stale (correctness over caching for
      // pathological cache IDs).
      $this->storePayload($cid, $data, $expire, $tags, NULL);
      return;
    }

    $new_lock = $old_lock === PHP_INT_MAX ? 0 : $old_lock + 1;
    if (apcu_cas($lock_key, $old_lock, $new_lock)) {
      $this->storePayload($cid, $data, $expire, $tags, $new_lock);
      $this->updateCreatedTimestamp($created_key, $old_created, $created_ms);
    }
    // If the compare-and-swap failed, another process advanced the counter
    // and has written, is writing, or is about to write this cache ID, so
    // there is nothing left to do. Skipping the write is safe because cache
    // consumers must tolerate best-effort semantics: a subsequent get()
    // either returns the other process' write or a cache miss. If the other
    // process dies before writing, the advanced counter stays in place and
    // the next set() call will acquire the lock again.
  }

  /**
   * Stores the payload entry, stamped with the writer's lock generation.
   *
   * Mirrors ApcuBackend::set() with one addition: the generation this
   * writer won is embedded in the payload, and getMultiple() only reports
   * an item as fresh when that stamp matches the current lock entry. This
   * closes the interleaving found by the accompanying TLA+ model: a writer
   * that stalls between winning its generation and storing can otherwise
   * overwrite a newer generation's payload with stale bytes that the newer
   * generation's watermark then vouches for.
   *
   * @param string $cid
   *   The cache ID of the data to store.
   * @param mixed $data
   *   The data to store in the cache.
   * @param int $expire
   *   The expiration timestamp, or CacheBackendInterface::CACHE_PERMANENT.
   * @param string[] $tags
   *   An array of tags to be stored with the cache item.
   * @param int|null $generation
   *   The lock generation this writer won, or NULL when the lock entry is
   *   unusable (readers will then never trust the payload as fresh).
   */
  protected function storePayload($cid, $data, $expire, array $tags, ?int $generation): void {
    $cache = new \stdClass();
    $cache->cid = $cid;
    $cache->created = round(microtime(TRUE), 3);
    $cache->expire = $expire;
    $cache->tags = implode(' ', $tags);
    $cache->checksum = $this->checksumProvider->getCurrentChecksum($tags);
    // APCu serializes/unserializes any structure itself.
    $cache->serialized = 0;
    $cache->data = $data;
    $cache->apcu_generation = $generation;

    // Expiration is handled by prepareItem(), not APCu.
    apcu_store($this->getApcuKey($cid), $cache);
  }

  /**
   * Updates the created timestamp entry for a cache item.
   *
   * @param string $created_key
   *   The APCu key of the created timestamp entry.
   * @param mixed $old_created
   *   The current value of the created timestamp entry, or NULL if the entry
   *   did not exist when it was fetched.
   * @param int $created_ms
   *   The new created timestamp in milliseconds.
   */
  protected function updateCreatedTimestamp(string $created_key, mixed $old_created, int $created_ms): void {
    if ($old_created === NULL) {
      // If another process creates the entry concurrently, it does so with
      // an almost identical timestamp, so losing the race needs no handling.
      apcu_add($created_key, $created_ms);
      return;
    }
    if (is_int($old_created)) {
      // If the compare-and-swap fails, another process refreshed the entry
      // concurrently with an almost identical timestamp.
      apcu_cas($created_key, $old_created, $created_ms);
    }
    // When the entry holds something else than an integer, a cache ID
    // collision replaced it with another value. It is ignored when reading,
    // so leave it alone.
  }

  /**
   * {@inheritdoc}
   */
  public function delete($cid): void {
    $this->deleteMultiple([$cid]);
  }

  /**
   * {@inheritdoc}
   */
  public function deleteMultiple(array $cids): void {
    $keys = [];
    foreach ($cids as $cid) {
      $key = $this->getApcuKey($cid);
      $keys[] = $key;
      $keys[] = $key . static::CREATED_SUFFIX;
      $keys[] = $key . static::LOCK_SUFFIX;
    }
    apcu_delete($keys);
  }

  /**
   * {@inheritdoc}
   */
  protected function getAll($prefix = '') {
    // Exclude the created timestamp and update lock entries, which are
    // implementation details of set() rather than cache items.
    return $this->getIterator('/^' . preg_quote($this->getApcuKey($prefix), '/') . '.*(?<!' . preg_quote(static::CREATED_SUFFIX, '/') . ')(?<!' . preg_quote(static::LOCK_SUFFIX, '/') . ')$/');
  }

}
