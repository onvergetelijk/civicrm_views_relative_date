<?php

namespace Drupal\civicrm_views_relative_date\Plugin\views\filter;

use Drupal\civicrm\Civicrm;
use Drupal\civicrm_entity\Plugin\views\filter\Date as CivicrmEntityDate;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\views\Attribute\ViewsFilter;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Date filter for CiviCRM custom fields, with relative CiviCRM periods.
 *
 * Adds nothing but a third value type to the filter civicrm_entity already
 * provides: every other comparison is still built by the parent, so a view
 * that uses a fixed date or an offset behaves exactly as before.
 *
 * @ingroup views_filter_handlers
 *
 * @see \Drupal\civicrm_views_relative_date\Plugin\views\filter\RelativeDateTrait
 */
#[ViewsFilter("civicrm_relative_date")]
class CivicrmDate extends CivicrmEntityDate {

  use RelativeDateTrait;

  /**
   * {@inheritdoc}
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, DateFormatterInterface $date_formatter, ?Civicrm $civicrm = NULL) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $date_formatter);
    $this->civicrm = $civicrm;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('date.formatter'),
      $container->get('civicrm')
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function defineOptions() {
    $options = parent::defineOptions();
    $this->relativeDateDefineOptions($options);

    return $options;
  }

  /**
   * {@inheritdoc}
   */
  protected function valueForm(&$form, FormStateInterface $form_state) {
    parent::valueForm($form, $form_state);
    $this->relativeDateValueForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function buildExposeForm(&$form, FormStateInterface $form_state) {
    parent::buildExposeForm($form, $form_state);
    $this->relativeDateExposeForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateValidTime(&$form, FormStateInterface $form_state, $operator, $value) {
    if (($value['type'] ?? '') === static::RELATIVE_TYPE) {
      // A period is picked from a list, there is nothing to parse.
      return;
    }
    parent::validateValidTime($form, $form_state, $operator, $value);
  }

  /**
   * {@inheritdoc}
   *
   * Same as CivicrmDateTime: without this a required exposed filter on a
   * relative period ran core's date validation on a plain string and failed
   * with a TypeError.
   */
  public function validateExposed(&$form, FormStateInterface $form_state): void {
    if ($this->isRelativeDate()) {
      // The exposed element is a select of known periods.
      return;
    }
    parent::validateExposed($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  protected function hasValidGroupedValue(array $group) {
    if (($group['value']['type'] ?? '') === static::RELATIVE_TYPE) {
      return !empty($group['value']['relative']);
    }

    return parent::hasValidGroupedValue($group);
  }

  /**
   * {@inheritdoc}
   */
  public function acceptExposedInput($input) {
    if (empty($this->options['exposed'])) {
      return TRUE;
    }
    if (!$this->isRelativeDate()) {
      return parent::acceptExposedInput($input);
    }

    return $this->acceptRelativeDateInput($input);
  }

  /**
   * {@inheritdoc}
   */
  public function adminSummary() {
    if ($this->isAGroup() || !$this->isRelativeDate()) {
      return parent::adminSummary();
    }

    return $this->relativeDateAdminSummary();
  }

  /**
   * {@inheritdoc}
   */
  protected function opBetween($field) {
    $boundaries = $this->getRelativeDateBoundaries();
    if ($boundaries === NULL) {
      if (!$this->relativeDateFailClosed($field)) {
        parent::opBetween($field);
      }
      return;
    }
    $this->relativeDateOpBetween($field, $boundaries);
  }

  /**
   * {@inheritdoc}
   */
  protected function opSimple($field) {
    $boundaries = $this->getRelativeDateBoundaries();
    if ($boundaries === NULL) {
      if (!$this->relativeDateFailClosed($field)) {
        parent::opSimple($field);
      }
      return;
    }
    $this->relativeDateOpSimple($field, $boundaries);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts() {
    return array_merge(parent::getCacheContexts(), $this->relativeDateCacheContexts());
  }

  /**
   * {@inheritdoc}
   */
  protected function formatRelativeDate($date) {
    return $this->getFieldDateFormat("'" . $date . "'");
  }

  /**
   * {@inheritdoc}
   */
  protected function formatRelativeField($field) {
    return $this->getFieldDateFormat($field);
  }

}
