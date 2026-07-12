<?php

namespace Drupal\Core\Cache;

/**
 * Defines a cache backend that can reuse previously fetched items in set().
 *
 * When a caller has already fetched a (possibly outdated) cache item and
 * decides to write the same cache ID again, backends implementing this
 * interface can compare the passed item with the new data and refresh the
 * stored item cheaply when the data did not change, instead of writing the
 * full payload again.
 *
 * This is used by \Drupal\Core\Cache\ChainedFastBackend, which writes all
 * items of a bin to the fast backend again whenever the bin was written to,
 * usually with unchanged data.
 *
 * @ingroup cache
 */
interface RefreshableCacheBackendInterface extends CacheBackendInterface {

  /**
   * Stores data for a cache ID, reusing a previously fetched item.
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
   *   @internal The item must originate from this backend's getMultiple().
   *   For such items, passing the item is never worse than omitting it:
   *   every internal mutation is a compare-and-swap from the witnessed
   *   values the item carries, so a stale item degrades to skipped work,
   *   never to a state that racing plain set() calls could not produce.
   *
   * @see \Drupal\Core\Cache\CacheBackendInterface::set()
   */
  public function set($cid, $data, $expire = CacheBackendInterface::CACHE_PERMANENT, array $tags = [], ?object $item = NULL): void;

}
