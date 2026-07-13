<?php

namespace Drupal\Core\Cache;

use Drupal\Component\Assertion\Inspector;

/**
 * Stores cache items in APCu, minimizing writes to shared memory.
 *
 * This backend behaves like \Drupal\Core\Cache\ApcuBackend, but splits every
 * cache item into up to three APCu entries:
 * - The payload entry, holding the cache item as stored by ApcuBackend,
 *   stamped with the lock generation that wrote it.
 * - A watermark entry: one integer packing the timestamp of the last set()
 *   call (milliseconds) with the generation it attests (see GEN_BITS).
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
 * Requires 64-bit PHP: the watermark packs a millisecond timestamp shifted
 * by GEN_BITS into one integer, which overflows on 32-bit builds.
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
   * Bits of the watermark entry reserved for the attested generation.
   *
   * The watermark packs (created milliseconds << GEN_BITS) | (generation
   * masked to GEN_BITS) into one integer, so a single apcu_cas() updates
   * the freshness timestamp and the generation it attests atomically.
   * Readers require the attested generation to match the payload's stamp;
   * without this coupling, a watermark written by one generation could
   * vouch for a payload stored by another (see the TLA+ model).
   */
  protected const GEN_BITS = 20;

  /**
   * Mask for the generation part of the watermark entry.
   */
  protected const GEN_MASK = (1 << self::GEN_BITS) - 1;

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
        // The watermark entry is refreshed by set() without rewriting the
        // payload, so it takes precedence over the created timestamp
        // embedded in the payload -- but only when its attested generation
        // and the payload's stamp agree with the current lock entry.
        $watermark = $result[$key . static::CREATED_SUFFIX] ?? NULL;
        $lock = $result[$key . static::LOCK_SUFFIX] ?? NULL;
        $item->apcu_watermark = is_int($watermark) ? $watermark : NULL;
        $item->apcu_lock = is_int($lock) ? $lock : NULL;
        $generation = $item->apcu_generation ?? NULL;
        if ($generation === NULL
          || $item->apcu_lock === NULL
          || $generation !== $item->apcu_lock
          || $item->apcu_watermark === NULL
          || ($item->apcu_watermark & static::GEN_MASK) !== ($generation & static::GEN_MASK)) {
          // No trustworthy freshness attestation: the payload was not
          // written by the current lock generation (a stalled writer's
          // store landed after a newer generation completed, or the
          // payload predates this backend), the watermark attests a
          // different generation, or a cell is missing or unusable.
          // Report the item as maximally stale so layered consumers
          // refetch it; the next write restores the match.
          $item->created = 0;
        }
        else {
          $item->created = ($item->apcu_watermark >> static::GEN_BITS) / 1000;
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

    // Truncate rather than round: rounding up would stamp freshness up to
    // half a millisecond into the future, the unsafe direction.
    $created_ms = (int) (microtime(TRUE) * 1000);

    if ($item !== NULL && property_exists($item, 'apcu_watermark') && $item->cid === $cid) {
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
      $old_watermark = $item->apcu_watermark;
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
      $old_watermark = $result[$created_key] ?? NULL;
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
      // Deliberately loose: consistent backends may return expire as a
      // numeric string (database drivers); strict comparison would force
      // the slow path on every such item.
      && $stored_expire == $expire
      && $stored_tags === implode(' ', $tags)
      && $this->checksumProvider->isValid($stored_checksum, $tags)
      && $stored_data === $data) {
      // The new watermark attests the generation whose payload was just
      // verified byte-identical.
      $this->updateWatermark($created_key, $old_watermark,
        ($created_ms << static::GEN_BITS) | ($stored_generation & static::GEN_MASK));
      return;
    }

    // The payload needs to be written. Elect a single writer by advancing
    // the lock generation counter with an atomic compare-and-swap, so that
    // concurrent set() calls for the same cache ID do not all pay for the
    // write-locked apcu_store() call.
    if ($old_lock === NULL) {
      // Initialize the lock entry with a RANDOM value: each (re-)creation
      // of the entry opens a fresh generation lineage, and randomization
      // makes a collision between lineages (the eviction-ABA the TLA+
      // model exhibits for deterministic restarts, including time-derived
      // ones under clock regression) improbable at ~2^-63 per pair --
      // orders of magnitude below hardware bit-flip rates. The model
      // verifies the design under the disjoint-lineage abstraction. If
      // another process beats us to the add, its value differs from ours,
      // the compare-and-swap below fails, and this write is skipped.
      $old_lock = random_int(1, PHP_INT_MAX - 1);
      apcu_add($lock_key, $old_lock);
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

    // Wrap to a fresh random lineage, never to a reusable small value.
    $new_lock = $old_lock === PHP_INT_MAX
      ? random_int(1, PHP_INT_MAX - 1)
      : $old_lock + 1;
    if (apcu_cas($lock_key, $old_lock, $new_lock)) {
      $this->storePayload($cid, $data, $expire, $tags, $new_lock);
      $this->updateWatermark($created_key, $old_watermark,
        ($created_ms << static::GEN_BITS) | ($new_lock & static::GEN_MASK));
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
   * Updates the watermark entry for a cache item.
   *
   * The watermark packs the created timestamp and the attested generation
   * into one integer (see GEN_BITS), so a single compare-and-swap updates
   * both atomically.
   *
   * @param string $created_key
   *   The APCu key of the watermark entry.
   * @param mixed $old_watermark
   *   The packed value witnessed when the cells were fetched, or NULL if
   *   the entry did not exist then.
   * @param int $new_watermark
   *   The new packed (created milliseconds, attested generation) value.
   */
  protected function updateWatermark(string $created_key, mixed $old_watermark, int $new_watermark): void {
    if ($old_watermark === NULL) {
      // If another process creates the entry concurrently, losing the add
      // race needs no handling: the winner's attestation stands.
      apcu_add($created_key, $new_watermark);
      return;
    }
    if (is_int($old_watermark)) {
      // If the compare-and-swap fails, another process updated the entry
      // concurrently; its attestation stands.
      apcu_cas($created_key, $old_watermark, $new_watermark);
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
