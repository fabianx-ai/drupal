<?php

namespace Drupal\Core\Cache;

/**
 * Defines a cache backend that can attest item freshness against an epoch.
 *
 * An epoch is an opaque string naming the point in time a caller considers
 * current, for example the last write timestamp of a cache bin. Backends
 * implementing this interface store the epoch together with the item, as one
 * atomic unit, and compare epochs instead of creation timestamps:
 * - set() with an epoch stores the item tagged with that epoch, and skips
 *   the write entirely when the stored item already carries the same epoch.
 * - getMultiple() with an epoch reports items stored under a different epoch
 *   as maximally stale (created = 0), so that callers refresh them.
 *
 * This is used by \Drupal\Core\Cache\ChainedFastBackend, which invalidates
 * all fast backend items of a bin whenever the bin is written. With an
 * epoch-attesting fast backend, re-validating an unchanged item after such
 * an invalidation costs one compare against the stored epoch instead of a
 * rewrite of the full payload, so the post-invalidation write stampede
 * degrades to reads.
 *
 * @ingroup cache
 */
interface RefreshableCacheBackendInterface extends CacheBackendInterface {

  /**
   * Returns data from the persistent cache, validated against an epoch.
   *
   * @param string[] $cids
   *   An array of cache IDs for the data to retrieve. This is passed by
   *   reference, and will have the IDs that were not found removed.
   * @param bool $allow_invalid
   *   (optional) If TRUE, cache items may be returned even if they have
   *   expired or been invalidated. Defaults to FALSE.
   * @param string|null $epoch
   *   (optional) The epoch the caller validates freshness against. Items
   *   stored under this epoch are returned with their created timestamp set
   *   to the epoch's numeric value; items stored under any other epoch (or
   *   without one) are returned with created = 0. The stored (item, epoch)
   *   pair is read atomically. When NULL, this method behaves like
   *   CacheBackendInterface::getMultiple().
   *
   * @return array
   *   An array of cache item objects indexed by cache ID.
   *
   * @see \Drupal\Core\Cache\CacheBackendInterface::getMultiple()
   */
  public function getMultiple(&$cids, $allow_invalid = FALSE, ?string $epoch = NULL);

  /**
   * Stores data in the persistent cache, tagged with an epoch.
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
   * @param string|null $epoch
   *   (optional) The epoch this write revalidates. When the stored item
   *   already carries this epoch, the backend skips the write entirely; the
   *   stored (item, epoch) pair is only ever replaced as one atomic unit.
   *   When NULL, this method behaves like CacheBackendInterface::set().
   *
   * @see \Drupal\Core\Cache\CacheBackendInterface::set()
   */
  public function set($cid, $data, $expire = CacheBackendInterface::CACHE_PERMANENT, array $tags = [], ?string $epoch = NULL): void;

}
