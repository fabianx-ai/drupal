<?php

namespace Drupal\Core\Cache;

/**
 * Wraps cache data that has already been serialized.
 *
 * ChainedFastBackend serializes cache data once and stores this wrapper in
 * both the consistent and the fast backend. Cache backends serialize
 * non-scalar data before storing it, but serializing this wrapper only
 * serializes one object with one string property: the cost no longer depends
 * on the depth of the wrapped data structure. This way the data is serialized
 * once for both backends, and once more only when a backend hands the item
 * back to a consumer.
 *
 * The wrapper makes the stored format self-describing: readers unwrap the
 * data when they find this wrapper and pass everything else through
 * unchanged. Cache entries that were written before this wrapper existed, or
 * by a process that does not use it, keep working.
 *
 * @see \Drupal\Core\Cache\ChainedFastBackend
 *
 * @ingroup cache
 */
final class SerializedCacheData {

  /**
   * Constructs a SerializedCacheData object.
   *
   * @param string $data
   *   The serialized data.
   */
  public function __construct(
    public readonly string $data,
  ) {
  }

  /**
   * Wraps data in a SerializedCacheData object, serializing it once.
   *
   * @param mixed $data
   *   The data to serialize and wrap.
   *
   * @return static
   *   The wrapped, serialized data.
   */
  public static function wrap(mixed $data): static {
    return new static(serialize($data));
  }

  /**
   * Unserializes the wrapped data.
   *
   * @return mixed
   *   The original data.
   */
  public function unwrap(): mixed {
    return unserialize($this->data);
  }

}
