<?php

/**
 * @file
 * Function signatures for APCu expiration identifier support.
 *
 * These functions are provided by the APCu patches from
 * https://github.com/krakjoe/apcu/issues/355 and
 * https://github.com/krakjoe/apcu/issues/356 and are not yet known to
 * PHPStan's function signature map. This file is only scanned for symbol
 * discovery and never executed.
 */

// phpcs:ignoreFile

if (!function_exists('apcu_add_ei')) {

  /**
   * Stores a value unless the stored expiration identifier already matches.
   *
   * @param array|string $key
   *   The cache key, or an array of key => value pairs.
   * @param string|int $expiration_identifier
   *   The identifier naming the version of the data.
   * @param mixed $value
   *   The value to store.
   * @param int $ttl
   *   The time to live.
   *
   * @return array|bool
   *   TRUE when stored, FALSE when the identifier already matched, or an
   *   array of failed keys for the array form.
   */
  function apcu_add_ei(array|string $key, string|int $expiration_identifier, mixed $value = NULL, int $ttl = 0): array|bool {
    return FALSE;
  }

}

if (!function_exists('apcu_fetch_ei')) {

  /**
   * Fetches values together with their expiration identifiers.
   *
   * @param array|string $key
   *   The cache key or an array of keys.
   *
   * @return array|false
   *   For each hit, an array with 'value' and 'ei' keys, read atomically.
   */
  function apcu_fetch_ei(array|string $key): array|false {
    return FALSE;
  }

}
