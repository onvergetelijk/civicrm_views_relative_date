<?php

namespace Drupal\civicrm_views_relative_date\Cache\Context;

use Drupal\civicrm\Civicrm;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Cache context for the current day, as CiviCRM sees it.
 *
 * A filter on a relative period such as "this fiscal year" or "this month"
 * changes meaning without anything in the database changing. A cache tag does
 * not help: a tag is invalidated by an event, and midnight passing is not one.
 * Neither does a max age: Views stores the cache metadata of a display in its
 * configuration (see DisplayPluginBase::getCacheMetadata()), so a computed
 * "seconds until midnight" is written once and never reconsidered.
 *
 * A cache context is evaluated per request. While the day stays the same the
 * cache key stays the same, and as soon as it is a new day a new variation
 * appears by itself.
 *
 * The value also carries the start of the fiscal year and the time zone: if
 * either setting changes, every period shifts and the cache should lapse too.
 *
 * @see \Drupal\civicrm_views_relative_date\Plugin\views\filter\RelativeDateTrait
 */
class CivicrmDateCacheContext implements CacheContextInterface {

  use StringTranslationTrait;

  /**
   * The CiviCRM service.
   *
   * @var \Drupal\civicrm\Civicrm
   */
  protected $civicrm;

  /**
   * Constructs the cache context.
   *
   * @param \Drupal\civicrm\Civicrm $civicrm
   *   The CiviCRM service.
   */
  public function __construct(Civicrm $civicrm) {
    $this->civicrm = $civicrm;
  }

  /**
   * {@inheritdoc}
   */
  public static function getLabel() {
    return t('Current day according to CiviCRM');
  }

  /**
   * {@inheritdoc}
   */
  public function getContext() {
    $fiscal_year = 'unknown';
    try {
      $this->civicrm->initialize();
      $start = \CRM_Core_Config::singleton()->fiscalYearStart ?? [];
      $fiscal_year = ($start['M'] ?? '?') . '-' . ($start['d'] ?? '?');
    }
    catch (\Throwable $e) {
      // Without CiviCRM the context falls back to the day alone: wider than
      // needed, but never wrong.
    }

    return date('Y-m-d') . '|' . date_default_timezone_get() . '|fy' . $fiscal_year;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata() {
    // The context adds no tags or max age of its own: it is the variation.
    return new CacheableMetadata();
  }

}
