<?php

declare(strict_types=1);

namespace Drupal\KernelTests\Core\Cache;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\ChainedFastBackend;
use Drupal\Core\Cache\DatabaseBackend;
use Drupal\Core\Cache\PhpBackend;
use Drupal\Core\Cache\SerializedCacheData;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit test of the fast chained backend using the generic cache unit test base.
 */
#[Group('Cache')]
#[RunTestsInSeparateProcesses]
class ChainedFastBackendTest extends GenericCacheBackendUnitTestBase {

  /**
   * Creates a new instance of ChainedFastBackend.
   *
   * @return \Drupal\Core\Cache\ChainedFastBackend
   *   A new ChainedFastBackend object.
   */
  protected function createCacheBackend($bin): ChainedFastBackend {
    $consistent_backend = new DatabaseBackend(\Drupal::service('database'), \Drupal::service('cache_tags.invalidator.checksum'), $bin, \Drupal::service('serialization.phpserialize'), \Drupal::service(TimeInterface::class), 100);
    $fast_backend = new PhpBackend($bin, \Drupal::service('cache_tags.invalidator.checksum'), \Drupal::service(TimeInterface::class));
    $backend = new ChainedFastBackend($consistent_backend, $fast_backend, $bin);
    // Explicitly register the cache bin as it can not work through the
    // cache bin list in the container.
    \Drupal::service('cache_tags.invalidator')->addInvalidator($backend);
    return $backend;
  }

  /**
   * Creates a consistent backend for direct access in wire format tests.
   */
  protected function createConsistentBackend(string $bin): DatabaseBackend {
    return new DatabaseBackend(\Drupal::service('database'), \Drupal::service('cache_tags.invalidator.checksum'), $bin, \Drupal::service('serialization.phpserialize'), \Drupal::service(TimeInterface::class), 100);
  }

  /**
   * Tests that data is stored serialized once, in both backends.
   */
  public function testSerializedWireFormat(): void {
    $bin = 'wire_format_test';
    $consistent = $this->createConsistentBackend($bin);
    $fast = new PhpBackend($bin, \Drupal::service('cache_tags.invalidator.checksum'), \Drupal::service(TimeInterface::class));

    // Set the last write timestamp to the past, so that the fast backend is
    // used immediately instead of after the grace period.
    $consistent->set(ChainedFastBackend::LAST_WRITE_TIMESTAMP_PREFIX . 'cache_' . $bin, round(microtime(TRUE), 3) - 60);
    $chained = new ChainedFastBackend($consistent, $fast, $bin);

    $data = ['a' => 1, 'nested' => ['b' => 2]];
    $chained->set('wire_item', $data);

    // The consistent backend holds the wrapped, serialized data.
    $raw = $consistent->get('wire_item');
    $this->assertInstanceOf(SerializedCacheData::class, $raw->data);
    $this->assertSame($data, $raw->data->unwrap());

    // Reading through the chained backend returns the original data, both
    // when it comes from the consistent backend and, on a repeated read,
    // from the fast backend.
    $this->assertSame($data, $chained->get('wire_item')->data);
    $raw_fast = $fast->get('wire_item');
    $this->assertInstanceOf(SerializedCacheData::class, $raw_fast->data);
    $this->assertSame($data, $chained->get('wire_item')->data);
  }

  /**
   * Tests that data written without the wrapper is passed through.
   */
  public function testRawDataPassthrough(): void {
    $bin = 'raw_data_test';
    $consistent = $this->createConsistentBackend($bin);
    $fast = new PhpBackend($bin, \Drupal::service('cache_tags.invalidator.checksum'), \Drupal::service(TimeInterface::class));

    // Set the last write timestamp to the past, so that the fast backend is
    // used immediately instead of after the grace period.
    $consistent->set(ChainedFastBackend::LAST_WRITE_TIMESTAMP_PREFIX . 'cache_' . $bin, round(microtime(TRUE), 3) - 60);
    $chained = new ChainedFastBackend($consistent, $fast, $bin);

    // Simulate an entry that a process without this feature wrote to the
    // shared consistent backend, or an entry that existed before this
    // feature was added.
    $data = ['legacy' => TRUE];
    $consistent->set('legacy_item', $data);
    $this->assertSame($data, $chained->get('legacy_item')->data);

    // Also simulate a raw entry in the fast backend.
    $fast->set('legacy_fast_item', $data);
    $this->assertSame($data, $chained->get('legacy_fast_item')->data);
  }

}
