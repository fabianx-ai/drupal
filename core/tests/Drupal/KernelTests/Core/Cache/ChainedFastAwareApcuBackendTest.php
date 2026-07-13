<?php

declare(strict_types=1);

namespace Drupal\KernelTests\Core\Cache;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\ApcuBackend;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\ChainedFastAwareApcuBackend;
use Drupal\Core\Cache\ChainedFastBackend;
use Drupal\Core\Cache\MemoryBackend;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the ChainedFastBackend aware APCu cache backend.
 *
 * Extends the ApcuBackend test case, so the whole generic cache backend test
 * suite runs against this backend as well.
 */
#[Group('Cache')]
#[RequiresPhpExtension('apcu')]
#[RunTestsInSeparateProcesses]
class ChainedFastAwareApcuBackendTest extends ApcuBackendTest {

  /**
   * {@inheritdoc}
   */
  protected function createCacheBackend($bin): ApcuBackend {
    return new ChainedFastAwareApcuBackend($bin, $this->databasePrefix, \Drupal::service('cache_tags.invalidator.checksum'), \Drupal::service(TimeInterface::class));
  }

  /**
   * Tests that setting unchanged data does not rewrite the payload.
   */
  public function testTimestampOnlyRefresh(): void {
    $backend = $this->getCacheBackend();
    $backend->set('apcu_refresh_test', 'some value');
    $key = $backend->getApcuKey('apcu_refresh_test');

    $raw_before = apcu_fetch($key);
    $created_before = $backend->get('apcu_refresh_test')->created;

    // Ensure a measurable clock difference at millisecond resolution.
    usleep(5000);
    $backend->set('apcu_refresh_test', 'some value');

    // The payload was not rewritten, but the created timestamp moved
    // forward.
    $raw_after = apcu_fetch($key);
    $this->assertSame($raw_before->created, $raw_after->created);
    $this->assertGreaterThan($created_before, $backend->get('apcu_refresh_test')->created);

    // Changing the data rewrites the payload.
    usleep(5000);
    $backend->set('apcu_refresh_test', 'another value');
    $raw_changed = apcu_fetch($key);
    $this->assertNotSame($raw_before->created, $raw_changed->created);
    $this->assertSame('another value', $backend->get('apcu_refresh_test')->data);

    // Changing only the tags also rewrites the payload.
    usleep(5000);
    $backend->set('apcu_refresh_test', 'another value', CacheBackendInterface::CACHE_PERMANENT, ['test_tag:1']);
    $raw_tagged = apcu_fetch($key);
    $this->assertNotSame($raw_changed->created, $raw_tagged->created);
    $this->assertSame(['test_tag:1'], $backend->get('apcu_refresh_test')->tags);

    // Passing a previously fetched item back into set() also refreshes the
    // created timestamp without rewriting the payload.
    $item = $backend->get('apcu_refresh_test');
    usleep(5000);
    $backend->set('apcu_refresh_test', 'another value', CacheBackendInterface::CACHE_PERMANENT, ['test_tag:1'], $item);
    $raw_after_item = apcu_fetch($key);
    $this->assertSame($raw_tagged->created, $raw_after_item->created);
    $this->assertGreaterThan($item->created, $backend->get('apcu_refresh_test')->created);

    // A passed item does not prevent writing changed data.
    $item = $backend->get('apcu_refresh_test');
    $backend->set('apcu_refresh_test', 'changed value', CacheBackendInterface::CACHE_PERMANENT, ['test_tag:1'], $item);
    $this->assertSame('changed value', $backend->get('apcu_refresh_test')->data);
  }

  /**
   * Tests that set() writes again after a cache tag invalidation.
   */
  public function testRefreshAfterTagInvalidation(): void {
    $backend = $this->getCacheBackend();
    $backend->set('apcu_tag_test', 'some value', CacheBackendInterface::CACHE_PERMANENT, ['test_tag:1']);
    Cache::invalidateTags(['test_tag:1']);
    $this->assertFalse($backend->get('apcu_tag_test'));

    // Setting identical data must revalidate the item, so the payload has
    // to be rewritten with a fresh checksum.
    $backend->set('apcu_tag_test', 'some value', CacheBackendInterface::CACHE_PERMANENT, ['test_tag:1']);
    $this->assertSame('some value', $backend->get('apcu_tag_test')->data);
  }

  /**
   * Tests that delete() removes the created timestamp and lock entries.
   */
  public function testHelperEntryCleanup(): void {
    $backend = $this->getCacheBackend();
    $backend->set('apcu_cleanup_test', 'some value');
    $key = $backend->getApcuKey('apcu_cleanup_test');

    $this->assertTrue(apcu_exists($key));
    $this->assertTrue(apcu_exists($key . ':apcu_created_time'));
    $this->assertTrue(apcu_exists($key . ':apcu_update_lock'));

    $backend->delete('apcu_cleanup_test');
    $this->assertFalse(apcu_exists($key));
    $this->assertFalse(apcu_exists($key . ':apcu_created_time'));
    $this->assertFalse(apcu_exists($key . ':apcu_update_lock'));
  }

  /**
   * Tests cache IDs that collide with the created timestamp and lock entries.
   */
  public function testHelperEntryCollision(): void {
    $backend = $this->getCacheBackend();
    $backend->set('collide', 'some value');

    // These cache IDs overwrite the lock and created timestamp entries of
    // 'collide' with a payload object.
    $backend->set('collide:apcu_update_lock', 'lock value');
    $backend->set('collide:apcu_created_time', 'created value');
    $this->assertSame('lock value', $backend->get('collide:apcu_update_lock')->data);
    $this->assertSame('created value', $backend->get('collide:apcu_created_time')->data);

    // Reading and writing the original item still works.
    $this->assertSame('some value', $backend->get('collide')->data);
    $backend->set('collide', 'new value');
    $this->assertSame('new value', $backend->get('collide')->data);
    $backend->set('collide', 'new value');
    $this->assertSame('new value', $backend->get('collide')->data);

    // The colliding items were not damaged by the writes to the original
    // item.
    $this->assertSame('lock value', $backend->get('collide:apcu_update_lock')->data);
    $this->assertSame('created value', $backend->get('collide:apcu_created_time')->data);
  }

  /**
   * Tests that a generation-mismatched payload is refused as fresh.
   *
   * Regression test for the interleaving found by the TLA+ model
   * (formal/RevalidationWatermarks.tla in the paper repository): a writer
   * that stalls between winning its lock generation and storing must not
   * have its stale bytes vouched for by a newer generation's watermark.
   * Readers compare the generation stamped into the payload against the
   * current lock entry; a mismatch reports the item as maximally stale.
   */
  public function testStaleGenerationRefused(): void {
    $backend = $this->getCacheBackend();
    $backend->set('gen_test', 'some value');
    $key = $backend->getApcuKey('gen_test');
    $this->assertGreaterThan(0, $backend->get('gen_test')->created);

    // Simulate a newer generation having completed after this payload's
    // writer won its own: advance the lock counter past the stamp.
    apcu_store($key . ':apcu_update_lock', 99);

    // Standalone consumers still get the data, but the item reports as
    // maximally stale, so layered consumers will refetch it.
    $item = $backend->get('gen_test');
    $this->assertSame('some value', $item->data);
    $this->assertSame(0, $item->created);

    // A subsequent set() with identical data must not take the fast path:
    // the payload is rewritten with the current generation and freshness
    // returns (self-healing rather than a permanent refetch loop).
    $backend->set('gen_test', 'some value', CacheBackendInterface::CACHE_PERMANENT, [], $item);
    $this->assertGreaterThan(0, $backend->get('gen_test')->created);
    $this->assertSame(100, apcu_fetch($key)->apcu_generation);
    $this->assertSame(100, apcu_fetch($key . ':apcu_created_time') & ((1 << 20) - 1));
  }

  /**
   * Tests recovery when the lock entry is evicted (generation ABA guard).
   *
   * Regression test for the eviction interleaving found by the TLA+ model:
   * if an evicted lock entry were re-created at a reused value, a stalled
   * writer's stale store could match the re-created counter and a newer
   * watermark. The lock entry is therefore re-created at a random value
   * (collision between lineages ~2^-63 per pair), and the watermark
   * attests the generation it vouches for.
   */
  public function testLockEvictionHeals(): void {
    $backend = $this->getCacheBackend();
    $backend->set('evict_test', 'some value');
    $key = $backend->getApcuKey('evict_test');
    $this->assertGreaterThan(0, $backend->get('evict_test')->created);

    // Simulate APCu evicting the lock entry under memory pressure.
    apcu_delete($key . ':apcu_update_lock');

    // Without a lock entry there is no trustworthy attestation.
    $item = $backend->get('evict_test');
    $this->assertSame('some value', $item->data);
    $this->assertSame(0, $item->created);

    // The next write re-creates the lock entry at a random value, so a
    // collision with any pre-eviction stamp is improbable (~2^-63).
    $backend->set('evict_test', 'some value', CacheBackendInterface::CACHE_PERMANENT, [], $item);
    $this->assertGreaterThan(0, $backend->get('evict_test')->created);
    $lock = apcu_fetch($key . ':apcu_update_lock');
    $this->assertGreaterThan(0, $lock);
    $this->assertSame($lock, apcu_fetch($key)->apcu_generation);
  }

  /**
   * Tests that ChainedFastBackend refreshes items without payload rewrites.
   */
  public function testChainedFastBackendRefresh(): void {
    $consistent = new MemoryBackend(\Drupal::service(TimeInterface::class));
    $fast = $this->getCacheBackend();
    $key = $fast->getApcuKey('chained_item');
    $bin = $this->getTestBin();

    $consistent->set('chained_item', 'chained data');

    // Set the last write timestamp to the past, so that the fast backend is
    // used immediately instead of after the grace period.
    $consistent->set(ChainedFastBackend::LAST_WRITE_TIMESTAMP_PREFIX . 'cache_' . $bin, round(microtime(TRUE), 3) - 60);
    $chained = new ChainedFastBackend($consistent, $fast, $bin);

    // The first read populates the fast backend.
    $cids = ['chained_item'];
    $items = $chained->getMultiple($cids);
    $this->assertSame('chained data', $items['chained_item']->data);
    $raw_initial = apcu_fetch($key);
    $this->assertSame('chained data', $raw_initial->data);

    // Move the last write timestamp between the fast item's created time and
    // now, so the fast item is considered outdated on the next read.
    usleep(5000);
    $consistent->set(ChainedFastBackend::LAST_WRITE_TIMESTAMP_PREFIX . 'cache_' . $bin, round(microtime(TRUE), 3));
    usleep(5000);

    // A new instance rereads the last write timestamp; the outdated fast item
    // gets refreshed from the consistent backend without a payload rewrite.
    $chained = new ChainedFastBackend($consistent, $fast, $bin);
    $cids = ['chained_item'];
    $items = $chained->getMultiple($cids);
    $this->assertSame('chained data', $items['chained_item']->data);
    $raw_refreshed = apcu_fetch($key);
    $this->assertSame($raw_initial->created, $raw_refreshed->created);

    // The refreshed item is now considered up to date again.
    $this->assertGreaterThan($consistent->get(ChainedFastBackend::LAST_WRITE_TIMESTAMP_PREFIX . 'cache_' . $bin)->data, $fast->get('chained_item')->created);
  }

}
