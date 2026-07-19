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
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the ChainedFastBackend aware APCu cache backend.
 *
 * Extends the ApcuBackend test case, so the whole generic cache backend test
 * suite runs against this backend as well; without an epoch it behaves like
 * its parent.
 */
#[Group('Cache')]
#[RequiresPhpExtension('apcu')]
#[RequiresFunction('apcu_add_ei')]
#[RunTestsInSeparateProcesses]
class ChainedFastAwareApcuBackendTest extends ApcuBackendTest {

  /**
   * {@inheritdoc}
   */
  protected function createCacheBackend($bin): ApcuBackend {
    return new ChainedFastAwareApcuBackend($bin, $this->databasePrefix, \Drupal::service('cache_tags.invalidator.checksum'), \Drupal::service(TimeInterface::class));
  }

  /**
   * Tests storing and revalidating against an epoch.
   */
  public function testEpochStoreAndRevalidate(): void {
    $backend = $this->getCacheBackend();
    $key = $backend->getApcuKey('apcu_epoch_test');

    $backend->set('apcu_epoch_test', 'some value', CacheBackendInterface::CACHE_PERMANENT, [], '1000.5');
    $raw_before = apcu_fetch($key);

    // The item revalidates its own epoch.
    $cids = ['apcu_epoch_test'];
    $items = $backend->getMultiple($cids, FALSE, '1000.5');
    $this->assertSame([], $cids);
    $this->assertSame('some value', $items['apcu_epoch_test']->data);
    $this->assertSame(1000.5, $items['apcu_epoch_test']->created);

    // A second set() under the same epoch is skipped entirely inside APCu,
    // even with different data: within one epoch the consistent data cannot
    // have changed (consistent writes advance the epoch), so racing writers
    // collapse to the first store.
    usleep(5000);
    $backend->set('apcu_epoch_test', 'racing value', CacheBackendInterface::CACHE_PERMANENT, [], '1000.5');
    $raw_after = apcu_fetch($key);
    $this->assertSame($raw_before->created, $raw_after->created);
    $this->assertSame('some value', $raw_after->data);

    // A set() under a new epoch replaces the item.
    $backend->set('apcu_epoch_test', 'new value', CacheBackendInterface::CACHE_PERMANENT, [], '2000.5');
    $cids = ['apcu_epoch_test'];
    $items = $backend->getMultiple($cids, FALSE, '2000.5');
    $this->assertSame('new value', $items['apcu_epoch_test']->data);
    $this->assertSame(2000.5, $items['apcu_epoch_test']->created);
  }

  /**
   * Tests that an epoch mismatch reports the item as maximally stale.
   */
  public function testEpochMismatchReportsStale(): void {
    $backend = $this->getCacheBackend();
    $backend->set('apcu_stale_test', 'some value', CacheBackendInterface::CACHE_PERMANENT, [], '1000.5');

    $cids = ['apcu_stale_test'];
    $items = $backend->getMultiple($cids, FALSE, '2000.5');
    $this->assertSame(0.0, (float) $items['apcu_stale_test']->created);
    $this->assertSame('some value', $items['apcu_stale_test']->data);
  }

  /**
   * Tests that an epoch-less set() invalidates any stored epoch.
   */
  public function testPlainSetClearsEpoch(): void {
    $backend = $this->getCacheBackend();
    $backend->set('apcu_plain_test', 'epoch value', CacheBackendInterface::CACHE_PERMANENT, [], '1000.5');

    // A plain set() stores without an identifier, so no epoch matches.
    $backend->set('apcu_plain_test', 'plain value');
    $cids = ['apcu_plain_test'];
    $items = $backend->getMultiple($cids, FALSE, '1000.5');
    $this->assertSame(0.0, (float) $items['apcu_plain_test']->created);
    $this->assertSame('plain value', $items['apcu_plain_test']->data);

    // Without an epoch the backend behaves like its parent.
    $this->assertSame('plain value', $backend->get('apcu_plain_test')->data);
  }

  /**
   * Tests that an item occupies a single APCu entry.
   */
  public function testSingleEntryPerItem(): void {
    $backend = $this->getCacheBackend();
    $backend->set('apcu_single_test', 'some value', CacheBackendInterface::CACHE_PERMANENT, [], '1000.5');

    $prefix = $backend->getApcuKey('apcu_single_test');
    $iterator = new \APCUIterator('/^' . preg_quote($prefix, '/') . '/');
    $this->assertSame(1, iterator_count($iterator));
  }

  /**
   * Tests that set() writes again after a cache tag invalidation.
   */
  public function testRefreshAfterTagInvalidation(): void {
    $backend = $this->getCacheBackend();
    $backend->set('apcu_tag_test', 'some value', CacheBackendInterface::CACHE_PERMANENT, ['test_tag:1'], '1000.5');
    Cache::invalidateTags(['test_tag:1']);

    $cids = ['apcu_tag_test'];
    $items = $backend->getMultiple($cids, FALSE, '1000.5');
    $this->assertSame([], $items);

    // Revalidating under a new epoch stores a fresh checksum.
    $backend->set('apcu_tag_test', 'some value', CacheBackendInterface::CACHE_PERMANENT, ['test_tag:1'], '2000.5');
    $cids = ['apcu_tag_test'];
    $items = $backend->getMultiple($cids, FALSE, '2000.5');
    $this->assertSame('some value', $items['apcu_tag_test']->data);
  }

  /**
   * Tests the write-once behavior through ChainedFastBackend.
   */
  public function testChainedFastWriteOnce(): void {
    $consistent = new MemoryBackend(\Drupal::service(TimeInterface::class));
    $fast = $this->getCacheBackend();
    $chained = new ChainedFastBackend($consistent, $fast, 'chained_test');
    $key = $fast->getApcuKey('chained_item');

    $chained->set('chained_item', 'some value');
    $this->assertSame('some value', $chained->get('chained_item')->data);
    $raw_first = apcu_fetch($key);
    $this->assertIsObject($raw_first);

    // Repeated gets revalidate against the stored epoch without rewriting.
    usleep(5000);
    $this->assertSame('some value', $chained->get('chained_item')->data);
    $this->assertSame($raw_first->created, apcu_fetch($key)->created);

    // A write to the bin outdates the fast backend. The next get refetches
    // from the consistent backend and re-attests the item under the new
    // epoch: exactly one store, after which gets revalidate again.
    usleep(5000);
    $chained->set('other_item', 'other value');
    $this->assertSame('some value', $chained->get('chained_item')->data);
    $raw_reattested = apcu_fetch($key);
    usleep(5000);
    $this->assertSame('some value', $chained->get('chained_item')->data);
    $this->assertSame($raw_reattested->created, apcu_fetch($key)->created);
  }

}
