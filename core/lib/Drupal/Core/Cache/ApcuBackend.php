<?php

namespace Drupal\Core\Cache;

use Drupal\Component\Assertion\Inspector;
use Drupal\Component\Datetime\TimeInterface;

/**
 * Stores cache items in the Alternative PHP Cache User Cache (APCu).
 */
class ApcuBackend implements CacheBackendInterface {

  /**
   * APCu key suffix for the entry holding an item's created timestamp.
   *
   * The timestamp of the last set() call for a cache item is stored as an
   * integer (milliseconds) in a separate APCu entry. Unlike the payload
   * entry, an integer entry can be updated with apcu_cas(), which does not
   * acquire a write lock on the shared memory segment. This allows
   * refreshing an unchanged cache item without rewriting its payload.
   */
  protected const CREATED_SUFFIX = ':apcu_created_time';

  /**
   * APCu key suffix for the entry holding an item's update lock.
   *
   * The lock entry holds an integer generation counter. A process may only
   * write the payload entry after advancing the counter with apcu_cas(),
   * which guarantees that under write contention exactly one process pays
   * for the (write-locked) apcu_store() call.
   */
  protected const LOCK_SUFFIX = ':apcu_update_lock';

  /**
   * The name of the cache bin to use.
   *
   * @var string
   */
  protected $bin;

  /**
   * Prefix for all keys in the storage that belong to this site.
   *
   * @var string
   */
  protected $sitePrefix;

  /**
   * Prefix for all keys in this cache bin.
   *
   * Includes the site-specific prefix in $sitePrefix.
   *
   * @var string
   */
  protected $binPrefix;

  /**
   * The cache tags checksum provider.
   *
   * @var \Drupal\Core\Cache\CacheTagsChecksumInterface
   */
  protected $checksumProvider;

  /**
   * Constructs a new ApcuBackend instance.
   *
   * @param string $bin
   *   The name of the cache bin.
   * @param string $site_prefix
   *   The prefix to use for all keys in the storage that belong to this site.
   * @param \Drupal\Core\Cache\CacheTagsChecksumInterface $checksum_provider
   *   The cache tags checksum provider.
   * @param \Drupal\Component\Datetime\TimeInterface|null $time
   *   The time service.
   */
  public function __construct(
    $bin,
    $site_prefix,
    CacheTagsChecksumInterface $checksum_provider,
    protected TimeInterface $time,
  ) {
    $this->bin = $bin;
    $this->sitePrefix = $site_prefix;
    $this->checksumProvider = $checksum_provider;
    $this->binPrefix = $this->sitePrefix . '::' . $this->bin . '::';
  }

  /**
   * Prepends the APCu user variable prefix for this bin to a cache item ID.
   *
   * @param string $cid
   *   The cache item ID to prefix.
   *
   * @return string
   *   The APCu key for the cache item ID.
   */
  public function getApcuKey($cid) {
    return $this->binPrefix . $cid;
  }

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
    // created timestamp and update lock entries; the created timestamp is
    // authoritative when it exists, and both raw values are attached to the
    // returned items so a later set() call can pass such an item back in to
    // avoid fetching the stored payload again.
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
      // cache tags for all returned cache items for preloading, this allows the
      // cache tag service to optimize cache tag lookups.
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
        if ($item->apcu_created !== NULL) {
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
   * Returns all cached items, optionally limited by a cache ID prefix.
   *
   * APCu is a memory cache, shared across all server processes. To prevent
   * cache item clashes with other applications/installations, every cache item
   * is prefixed with a unique string for this site. Therefore, functions like
   * apcu_clear_cache() cannot be used, and instead, a list of all cache items
   * belonging to this application need to be retrieved through this method
   * instead.
   *
   * @param string $prefix
   *   (optional) A cache ID prefix to limit the result to.
   *
   * @return \APCUIterator
   *   An APCUIterator containing matched items.
   */
  protected function getAll($prefix = '') {
    // Exclude the created timestamp and update lock entries, which are
    // implementation details of set() rather than cache items.
    return $this->getIterator('/^' . preg_quote($this->getApcuKey($prefix), '/') . '.*(?<!' . preg_quote(static::CREATED_SUFFIX, '/') . ')(?<!' . preg_quote(static::LOCK_SUFFIX, '/') . ')$/');
  }

  /**
   * Prepares a cached item.
   *
   * Checks that the item is either permanent or did not expire.
   *
   * @param object $cache
   *   An item loaded from self::get() or self::getMultiple().
   * @param bool $allow_invalid
   *   If TRUE, a cache item may be returned even if it is expired or has been
   *   invalidated. See ::get().
   *
   * @return mixed
   *   The cache item or FALSE if the item expired.
   */
  protected function prepareItem($cache, $allow_invalid) {
    if (!isset($cache->data)) {
      return FALSE;
    }

    $cache->tags = $cache->tags ? explode(' ', $cache->tags) : [];

    // Check expire time.
    $cache->valid = $cache->expire == Cache::PERMANENT || $cache->expire >= $this->time->getRequestTime();

    // Check if invalidateTags() has been called with any of the entry's tags.
    if (!$this->checksumProvider->isValid($cache->checksum, $cache->tags)) {
      $cache->valid = FALSE;
    }

    if (!$allow_invalid && !$cache->valid) {
      return FALSE;
    }

    return $cache;
  }

  /**
   * Stores data for a cache ID.
   *
   * In addition to the parameters defined by the interface, a cache item
   * previously returned by getMultiple() for the same cache ID may be passed
   * in. This avoids fetching the stored payload again when deciding whether
   * the payload needs to be written at all.
   *
   * @param string $cid
   *   The cache ID of the data to store.
   * @param mixed $data
   *   The data to store in the cache.
   * @param int $expire
   *   One of the following values:
   *   - CacheBackendInterface::CACHE_PERMANENT: Indicates that the item
   *     should not be removed unless it is deleted explicitly.
   *   - A Unix timestamp: Indicates that the item will be considered invalid
   *     after this time, i.e. it will not be returned by get() unless
   *     $allow_invalid has been set to TRUE. When the item has expired, it
   *     may be permanently deleted by the garbage collector at any time.
   * @param string[] $tags
   *   An array of tags to be stored with the cache item. These should
   *   normally identify objects used to build the cache item, which should
   *   trigger cache invalidation when updated.
   * @param object|null $item
   *   (optional) A cache item previously returned by getMultiple() for the
   *   same cache ID, possibly with outdated data. Defaults to NULL.
   *
   * @see \Drupal\Core\Cache\CacheBackendInterface::set()
   */
  public function set($cid, $data, $expire = CacheBackendInterface::CACHE_PERMANENT, array $tags = [], ?object $item = NULL) {
    assert(Inspector::assertAllStrings($tags), 'Cache tags must be strings.');
    $tags = array_unique($tags);

    $key = $this->getApcuKey($cid);
    $created_key = $key . static::CREATED_SUFFIX;
    $lock_key = $key . static::LOCK_SUFFIX;

    $created = round(microtime(TRUE), 3);
    $created_ms = (int) round($created * 1000);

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
      $old_created = $item->apcu_created;
      $old_lock = $item->apcu_lock;
    }
    else {
      $result = apcu_fetch([$key, $created_key, $lock_key]);
      $stored = $result[$key] ?? NULL;
      $payload_exists = is_object($stored);
      $stored_data = $payload_exists ? $stored->data : NULL;
      $stored_expire = $payload_exists ? $stored->expire : NULL;
      $stored_tags = $payload_exists ? $stored->tags : NULL;
      $stored_checksum = $payload_exists ? $stored->checksum : NULL;
      $old_created = $result[$created_key] ?? NULL;
      $old_lock = $result[$lock_key] ?? NULL;
    }

    // If the stored payload would not change, only refresh the created
    // timestamp entry. Under the ChainedFastBackend, every write to a bin
    // outdates all fast backend items at once, after which each item gets
    // written again with unchanged data just to renew its created timestamp.
    // Updating an integer with apcu_cas() does not acquire a write lock on
    // the shared memory segment, so unlike apcu_store() it does not block
    // concurrent readers, and the payload is written only once for as long
    // as the data does not change.
    if ($payload_exists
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
      // Fall back to writing the payload directly.
      $this->setWithoutLock($cid, $data, $expire, $tags, $created);
      return;
    }

    if (apcu_cas($lock_key, $old_lock, $old_lock === PHP_INT_MAX ? 0 : $old_lock + 1)) {
      $this->setWithoutLock($cid, $data, $expire, $tags, $created);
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
   * Stores data for a cache ID without acquiring the update lock.
   *
   * @param string $cid
   *   The cache ID of the data to store.
   * @param mixed $data
   *   The data to store in the cache.
   * @param int $expire
   *   One of the following values:
   *   - CacheBackendInterface::CACHE_PERMANENT: Indicates that the item
   *     should not be removed unless it is deleted explicitly.
   *   - A Unix timestamp: Indicates that the item will be considered invalid
   *     after this time, i.e. it will not be returned by get() unless
   *     $allow_invalid has been set to TRUE. When the item has expired, it
   *     may be permanently deleted by the garbage collector at any time.
   * @param string[] $tags
   *   An array of tags to be stored with the cache item. These should
   *   normally identify objects used to build the cache item, which should
   *   trigger cache invalidation when updated.
   * @param float|null $created
   *   (optional) The created timestamp to store with the cache item, in
   *   seconds with millisecond precision. Defaults to the current time.
   *
   * @see \Drupal\Core\Cache\CacheBackendInterface::set()
   */
  protected function setWithoutLock($cid, $data, $expire = CacheBackendInterface::CACHE_PERMANENT, array $tags = [], ?float $created = NULL): void {
    assert(Inspector::assertAllStrings($tags), 'Cache tags must be strings.');
    $tags = array_unique($tags);
    $cache = new \stdClass();
    $cache->cid = $cid;
    $cache->created = $created ?? round(microtime(TRUE), 3);
    $cache->expire = $expire;
    $cache->tags = implode(' ', $tags);
    $cache->checksum = $this->checksumProvider->getCurrentChecksum($tags);
    // APCu serializes/unserializes any structure itself.
    $cache->serialized = 0;
    $cache->data = $data;

    // Expiration is handled by our own prepareItem(), not APCu.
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
  public function setMultiple(array $items = []) {
    foreach ($items as $cid => $item) {
      $this->set($cid, $item['data'], $item['expire'] ?? CacheBackendInterface::CACHE_PERMANENT, $item['tags'] ?? []);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function delete($cid) {
    $this->deleteMultiple([$cid]);
  }

  /**
   * {@inheritdoc}
   */
  public function deleteMultiple(array $cids) {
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
  public function deleteAll() {
    apcu_delete($this->getIterator('/^' . preg_quote($this->binPrefix, '/') . '/'));
  }

  /**
   * {@inheritdoc}
   */
  public function garbageCollection() {
    // APCu performs garbage collection automatically.
  }

  /**
   * {@inheritdoc}
   */
  public function removeBin() {
    apcu_delete($this->getIterator('/^' . preg_quote($this->binPrefix, '/') . '/'));
  }

  /**
   * {@inheritdoc}
   */
  public function invalidate($cid) {
    $this->invalidateMultiple([$cid]);
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateMultiple(array $cids) {
    foreach ($this->getMultiple($cids) as $cache) {
      $this->set($cache->cid, $cache->data, $this->time->getRequestTime() - 1, $cache->tags);
    }
  }

  /**
   * Instantiates and returns the APCUIterator class.
   *
   * @param mixed $search
   *   A PCRE regular expression that matches against APC key names, either as a
   *   string for a single regular expression, or as an array of regular
   *   expressions. Or, optionally pass in NULL to skip the search.
   * @param int $format
   *   The desired format, as configured with one or more of the APC_ITER_*
   *   constants.
   * @param int $chunk_size
   *   The chunk size. Must be a value greater than 0. The default value is 100.
   * @param int $list
   *   The type to list. Either pass in APC_LIST_ACTIVE or APC_LIST_DELETED.
   *
   * @return \APCUIterator
   *   An APCUIterator class.
   */
  protected function getIterator($search = NULL, $format = APC_ITER_ALL, $chunk_size = 100, $list = APC_LIST_ACTIVE) {
    return new \APCUIterator($search, $format, $chunk_size, $list);
  }

}
