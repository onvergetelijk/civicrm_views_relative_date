<?php

namespace Drupal\Tests\civicrm_views_relative_date\Kernel;

use Drupal\Core\Form\OptGroup;
use Drupal\Tests\civicrm_entity\Kernel\Handler\KernelHandlerTestBase;
use Drupal\views\Views;

/**
 * Tests filtering on a relative period defined by CiviCRM.
 *
 * @group civicrm_views_relative_date
 *
 * @see \Drupal\civicrm_views_relative_date\Plugin\views\filter\CivicrmDate
 */
final class FilterDateRelativeTest extends KernelHandlerTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'civicrm', 'civicrm_entity', 'field', 'filter', 'text',
    'options', 'link', 'datetime', 'civicrm_entity_test_views',
    'civicrm_views_relative_date',
  ];

  /**
   * {@inheritdoc}
   */
  public static $testViews = ['test_view'];

  /**
   * {@inheritdoc}
   */
  protected $columnMap = [
    'contact_type' => 'contact_type',
    'display_name' => 'display_name',
  ];

  /**
   * Tests the periods offered in the filter form.
   */
  public function testRelativeDateOptions() {
    $view = Views::getView('test_view');
    $view->setDisplay();
    $handler = $this->getFilterHandler($view, ['type' => 'civicrm_relative', 'relative' => 'this.year'], '=');

    $method = new \ReflectionMethod($handler, 'getRelativeDateOptions');
    $method->setAccessible(TRUE);
    $options = $method->invoke($handler);

    // The list is grouped per unit and read from CiviCRM, so assert on what
    // every stock installation has rather than on an exact list.
    $flat = OptGroup::flattenOptions($options);
    $this->assertArrayHasKey('this.year', $flat);
    $this->assertArrayHasKey('previous.year', $flat);
    $this->assertArrayHasKey('this.fiscal_year', $flat);

    // A period without any boundary would silently drop the condition from the
    // query, so it must not be offered.
    foreach (array_keys($flat) as $period) {
      [$from, $to] = \CRM_Utils_Date::getFromTo($period);
      $this->assertTrue(!empty($from) || !empty($to), "Period $period resolves to a boundary.");
    }
  }

  /**
   * Tests the calendar year periods.
   */
  public function testCalendarYear() {
    $this->assertPeriodResult('this.year', '=', ['This year']);
    $this->assertPeriodResult('previous.year', '=', ['Previous year']);
    $this->assertPeriodResult('next.year', '=', ['Next year']);

    // "!=" is everything outside the period.
    $this->assertPeriodResult('this.year', '!=', ['Previous year', 'Next year']);

    // The comparison operators are measured against the boundary they point
    // at: everything before this year starts, and everything after it ends.
    $this->assertPeriodResult('this.year', '<', ['Previous year']);
    $this->assertPeriodResult('this.year', '>', ['Next year']);
    $this->assertPeriodResult('this.year', '>=', ['This year', 'Next year']);
    $this->assertPeriodResult('this.year', '<=', ['Previous year', 'This year']);

    // "between" covers the whole period, like "=".
    $this->assertPeriodResult('this.year', 'between', ['This year']);
    $this->assertPeriodResult('this.year', 'not between', ['Previous year', 'Next year']);
  }

  /**
   * Tests that the fiscal year follows the fiscalYearStart setting.
   *
   * This is the reason the relative periods are resolved by CiviCRM instead of
   * being computed here: a site whose fiscal year does not start in January
   * gets a different window for the same filter, without touching the view.
   */
  public function testFiscalYearFollowsSetting() {
    // With the default setting the fiscal year equals the calendar year.
    \Civi::settings()->set('fiscalYearStart', ['M' => 1, 'd' => 1]);
    \CRM_Core_Config::singleton(TRUE, TRUE);
    [$from] = \CRM_Utils_Date::getFromTo('this.fiscal_year');
    $this->assertSame(date('Y') . '0101000000', (string) $from);

    // Moving the start of the fiscal year moves the window with it.
    \Civi::settings()->set('fiscalYearStart', ['M' => 7, 'd' => 1]);
    \CRM_Core_Config::singleton(TRUE, TRUE);
    [$from, $to] = \CRM_Utils_Date::getFromTo('this.fiscal_year');
    $expected_year = (int) date('n') >= 7 ? (int) date('Y') : (int) date('Y') - 1;
    $this->assertSame($expected_year . '0701000000', (string) $from);
    $this->assertSame(($expected_year + 1) . '0630235959', (string) $to);

    // And the filter uses that window. The contacts are dated 15 June of the
    // previous, this and next calendar year. Before July the current fiscal
    // year runs from July last year to June this year and holds "This year";
    // from July on it runs from July this year to June next year and holds
    // "Next year".
    $expected = (int) date('n') >= 7 ? ['Next year'] : ['This year'];
    $this->assertPeriodResult('this.fiscal_year', '=', $expected, FALSE);
  }

  /**
   * Asserts which contacts a relative period selects.
   *
   * @param string $period
   *   The CiviCRM period, for instance "this.year".
   * @param string $operator
   *   The filter operator.
   * @param array $expected
   *   The last names of the contacts that should be returned, in any order.
   * @param bool $sorted
   *   Whether the expectation is already in result order.
   */
  protected function assertPeriodResult($period, $operator, array $expected, $sorted = TRUE) {
    $view = Views::getView('test_view');
    $view->setDisplay();
    $this->getFilterHandler($view, ['type' => 'civicrm_relative', 'relative' => $period], $operator);

    $this->executeView($view);

    $actual = [];
    foreach ($view->result as $row) {
      $actual[] = $view->field['display_name']->getValue($row);
    }
    $actual = array_map(static fn ($name) => trim(str_replace('Contact', '', $name)), $actual);
    sort($actual);
    $expected = array_map(static fn ($name) => $name, $expected);
    sort($expected);

    $this->assertSame($expected, $actual, "Period $period with operator $operator.");
    $view->destroy();
  }

  /**
   * Configures the date filter on the view and returns its handler.
   *
   * @param \Drupal\views\ViewExecutable $view
   *   The view.
   * @param array $value
   *   The filter value.
   * @param string $operator
   *   The filter operator.
   *
   * @return \Drupal\civicrm_entity\Plugin\views\filter\Date
   *   The configured handler.
   */
  protected function getFilterHandler($view, array $value, $operator) {
    $view->displayHandlers->get('default')->overrideOption('filters', [
      'test_date_1' => [
        'id' => 'test_date_1',
        'table' => 'civicrm_value_test_1',
        'field' => 'test_date_1',
        'value' => $value,
        'operator' => $operator,
        'entity_type' => 'civicrm_contact',
        'entity_field' => 'custom_1',
        'plugin_id' => 'civicrm_relative_date',
      ],
    ]);
    $view->initHandlers();

    return $view->filter['test_date_1'];
  }

  /**
   * {@inheritdoc}
   */
  protected function setUpFixtures() {
    /** @var \Drupal\civicrm_entity\CiviCrmApi $civicrm_api */
    $civicrm_api = $this->container->get('civicrm_entity.api');

    $result = $civicrm_api->save('CustomGroup', [
      'title' => 'Test',
      'extends' => 'Individual',
    ]);
    $result = reset($result['values']);

    $civicrm_api->save('CustomField', [
      'custom_group_id' => $result['id'],
      'label' => 'Test date',
      "data_type" => 'Date',
      "html_type" => 'Select Date',
    ]);

    foreach ($this->createSampleData() as $contact) {
      $civicrm_api->save('Contact', $contact);
    }

    drupal_flush_all_caches();
  }

  /**
   * Create sample data.
   *
   * Mid June is used on purpose: it is far enough from either end of the year
   * that the calendar year assertions cannot flip around new year's eve, and
   * it sits in a different fiscal year depending on the fiscalYearStart
   * setting, which is what ::testFiscalYearFollowsSetting() relies on.
   */
  protected function createSampleData() {
    $year = (int) date('Y');

    return [
      [
        'first_name' => 'Previous',
        'last_name' => 'year',
        'contact_type' => 'Individual',
        'custom_1' => ($year - 1) . '-06-15 12:00:00',
      ],
      [
        'first_name' => 'This',
        'last_name' => 'year',
        'contact_type' => 'Individual',
        'custom_1' => $year . '-06-15 12:00:00',
      ],
      [
        'first_name' => 'Next',
        'last_name' => 'year',
        'contact_type' => 'Individual',
        'custom_1' => ($year + 1) . '-06-15 12:00:00',
      ],
    ];
  }

}
