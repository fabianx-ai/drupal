<?php

declare(strict_types=1);

namespace Drupal\KernelTests\Core\Cache;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\ApcuBackend;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the APCu cache backend.
 */
#[Group('Cache')]
#[RequiresPhpExtension('apcu')]
#[RunTestsInSeparateProcesses]
class ApcuBackendTest extends GenericCacheBackendUnitTestBase {

  /**
   * {@inheritdoc}
   */
  protected function createCacheBackend($bin): ApcuBackend {
    return new ApcuBackend($bin, $this->databasePrefix, \Drupal::service('cache_tags.invalidator.checksum'), \Drupal::service(TimeInterface::class));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->cacheBackends as $bin => $cache_backend) {
      $this->cacheBackends[$bin]->removeBin();
    }
    parent::tearDown();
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
   * Tests that invalidation keeps the item's data and tags.
   */
  public function testInvalidateKeepsDataAndTags(): void {
    $backend = $this->getCacheBackend();
    $backend->set('apcu_invalidate_test', 'some value', CacheBackendInterface::CACHE_PERMANENT, ['test_tag:1']);
    $backend->invalidate('apcu_invalidate_test');

    $this->assertFalse($backend->get('apcu_invalidate_test'));
    $cached = $backend->get('apcu_invalidate_test', TRUE);
    $this->assertSame('some value', $cached->data);
    $this->assertSame(['test_tag:1'], $cached->tags);
  }

  /**
   * {@inheritdoc}
   */
  public function testSetGet(): void {
    parent::testSetGet();

    // Make sure entries are permanent (i.e. no TTL).
    $backend = $this->getCacheBackend($this->getTestBin());
    $key = $backend->getApcuKey('TEST8');

    $iterator = new \APCUIterator('/^' . $key . '/');
    $found = FALSE;
    foreach ($iterator as $item) {
      $this->assertEquals(0, $item['ttl']);
      $found = TRUE;
    }
    $this->assertTrue($found);
  }

}
