<?php

namespace Drupal\Core\Cache;

use Drupal\Component\Assertion\Inspector;

/**
 * Stores cache items in APCu, minimizing writes to shared memory.
 *
 * This backend behaves like \Drupal\Core\Cache\ApcuBackend, but implements
 * \Drupal\Core\Cache\RefreshableCacheBackendInterface on top of APCu's
 * expiration identifiers: each item is stored as one APCu entry tagged with
 * the caller's epoch, using apcu_add_ei().
 *
 * apcu_add_ei() stores the item unless the stored entry already carries the
 * same identifier. The match is decided inside APCu while holding a read
 * lock only, so after \Drupal\Core\Cache\ChainedFastBackend outdates a bin,
 * the usual write stampede — every process rewriting every item with
 * unchanged data just to advance its timestamp — degrades to concurrent
 * read-locked identifier compares. The payload is written once per epoch
 * transition, by exactly one process.
 *
 * The stored (item, epoch) pair is one APCu entry, written and read
 * atomically (apcu_fetch_ei()). A stale writer can only ever install its
 * own consistent pair, which readers under a newer epoch report as
 * maximally stale; the torn payload/attestation states that a multi-entry
 * emulation has to defend against cannot be represented.
 *
 * Requires APCu with apcu_add_ei() and apcu_fetch_ei().
 *
 * @ingroup cache
 */
class ChainedFastAwareApcuBackend extends ApcuBackend implements RefreshableCacheBackendInterface {

  /**
   * Prefix for the APCu expiration identifier holding an item's epoch.
   */
  protected const EPOCH_PREFIX = 'cfa:';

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
  public function getMultiple(&$cids, $allow_invalid = FALSE, ?string $epoch = NULL) {
    if ($epoch === NULL) {
      return parent::getMultiple($cids, $allow_invalid);
    }

    $map = [];
    foreach ($cids as $cid) {
      $map[$this->getApcuKey($cid)] = $cid;
    }

    $result = apcu_fetch_ei(array_keys($map));
    $cache = [];
    if ($result) {
      // Before checking the validity of each item individually, register the
      // cache tags for all returned cache items for preloading, this allows
      // the cache tag service to optimize cache tag lookups.
      if ($this->checksumProvider instanceof CacheTagsChecksumPreloadInterface) {
        $tags_for_preload = [];
        foreach ($result as $pair) {
          if (!empty($pair['value']->tags)) {
            $tags_for_preload[] = explode(' ', $pair['value']->tags);
          }
        }
        $this->checksumProvider->registerCacheTagsForPreload(array_merge(...$tags_for_preload));
      }
      foreach ($result as $key => $pair) {
        $item = $this->prepareItem($pair['value'], $allow_invalid);
        if (!$item) {
          continue;
        }
        // The item revalidates the caller's epoch if and only if it was
        // stored under it. The pair was read atomically, so the epoch always
        // describes exactly these bytes; anything else is reported as
        // maximally stale and gets refreshed by the caller.
        $item->created = $pair['ei'] === static::EPOCH_PREFIX . $epoch
          ? (float) $epoch
          : 0;
        $cache[$map[$key]] = $item;
      }
    }

    $cids = array_diff($cids, array_keys($cache));
    return $cache;
  }

  /**
   * {@inheritdoc}
   */
  public function set($cid, $data, $expire = CacheBackendInterface::CACHE_PERMANENT, array $tags = [], ?string $epoch = NULL): void {
    if ($epoch === NULL) {
      parent::set($cid, $data, $expire, $tags);
      return;
    }

    assert(Inspector::assertAllStrings($tags), 'Cache tags must be strings.');
    $tags = array_unique($tags);

    $cache = new \stdClass();
    $cache->cid = $cid;
    $cache->created = round(microtime(TRUE), 3);
    $cache->expire = $expire;
    $cache->tags = implode(' ', $tags);
    $cache->checksum = $this->checksumProvider->getCurrentChecksum($tags);
    // APCu serializes/unserializes any structure itself.
    $cache->serialized = 0;
    $cache->data = $data;

    // Store unless the stored item already revalidates this epoch. On a
    // match, APCu skips the write while holding only a read lock; the
    // stampede after a bin invalidation collapses to one store. Expiration
    // is handled by prepareItem(), not APCu.
    apcu_add_ei($this->getApcuKey($cid), static::EPOCH_PREFIX . $epoch, $cache);
  }

}
