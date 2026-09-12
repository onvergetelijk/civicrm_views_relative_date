<?php

namespace Drupal\civicrm_views_relative_date\Plugin\views\filter;

use Drupal\civicrm\Civicrm;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\datetime\Plugin\views\filter\Date as DateTimeDate;
use Drupal\views\Attribute\ViewsFilter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Date filter for CiviCRM datetime fields, with relative CiviCRM periods.
 *
 * CiviCRM date fields are exposed to Views as datetime fields, so they are
 * handled by the datetime module's filter. This subclass adds nothing but the
 * relative periods CiviCRM defines, such as the current fiscal year; every
 * other value type behaves exactly as it did before, because the comparison is
 * still built by the parent class.
 *
 * @ingroup views_filter_handlers
 *
 * @see \Drupal\civicrm_views_relative_date\Plugin\views\filter\RelativeDateTrait
 */
#[ViewsFilter("civicrm_relative_datetime")]
class CivicrmDateTime extends DateTimeDate {

  use RelativeDateTrait;

  /**
   * {@inheritdoc}
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, DateFormatterInterface $date_formatter, RequestStack $request_stack, ?Civicrm $civicrm = NULL) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $date_formatter, $request_stack);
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
      $container->get('request_stack'),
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
    // The column is compared in its storage format, which for a date only
    // field drops the time part. Both sides of the comparison go through
    // ::getDateField() with the same offset setting, so they stay aligned.
    $stored = $this->dateFormat === DateTimeItemInterface::DATE_STORAGE_FORMAT
      ? substr($date, 0, 10)
      : str_replace(' ', 'T', $date);

    return $this->query->getDateFormat($this->query->getDateField("'" . $stored . "'", TRUE, $this->calculateOffset), $this->dateFormat, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  protected function formatRelativeField($field) {
    return $this->query->getDateFormat($this->query->getDateField($field, TRUE, $this->calculateOffset), $this->dateFormat, TRUE);
  }

}
