<?php

namespace Drupal\Tests\civicrm_views_relative_date\Kernel;

use Drupal\Core\Form\FormState;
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
    // This module's own term, offered next to CiviCRM's.
    $this->assertArrayHasKey($handler::FISCAL_YEAR_AHEAD, $flat);

    // A period without any boundary would silently drop the condition from the
    // query, so it must not be offered. Resolving goes through the filter and
    // not straight to CiviCRM: FISCAL_YEAR_AHEAD is ours, and CiviCRM returns
    // nothing for a term it does not know.
    $resolve = new \ReflectionMethod($handler, 'resolvePeriod');
    $resolve->setAccessible(TRUE);
    foreach (array_keys($flat) as $period) {
      [$from, $to] = $resolve->invoke($handler, $period);
      $this->assertTrue(!empty($from) || !empty($to), "Period $period resolves to a boundary.");
    }
  }

  /**
   * Tests that the own fiscal year period looks ahead near the year's end.
   *
   * The point of this period is that a block about "this year's camp" makes
   * way for next season three weeks before the fiscal year turns, instead of
   * showing last summer until the very last day. That switch is the whole
   * feature, and it only shows itself on three days of the year, so it is
   * resolved against a fixed moment here rather than against the clock.
   */
  public function testFiscalYearAheadSwitchesBeforeTheYearEnds() {
    $view = Views::getView('test_view');
    $view->setDisplay();
    $handler = $this->getFilterHandler($view, ['type' => 'civicrm_relative', 'relative' => 'this.year'], '=');

    $resolve = new \ReflectionMethod($handler, 'resolvePeriod');
    $resolve->setAccessible(TRUE);

    \Civi::settings()->set('fiscalYearStart', ['M' => 11, 'd' => 1]);
    \CRM_Core_Config::singleton(TRUE, TRUE);

    $huidig = \CRM_Utils_Date::getFromTo('this.fiscal_year');
    $volgend = \CRM_Utils_Date::getFromTo('next.fiscal_year');
    $this->assertNotSame($huidig, $volgend, 'This and next fiscal year are the same window.');

    // The moments are measured back from the real end of the fiscal year.
    // resolvePeriod() reads that end from the clock, so fixed dates would make
    // this test go red by itself after the year turns (see the fiscal year
    // pitfall in /usr/local/bin/testing/README.md).
    $einde = \DateTime::createFromFormat('YmdHis', $huidig[1])->getTimestamp();

    // Well inside the fiscal year: the current one.
    $ruim = $resolve->invoke($handler, $handler::FISCAL_YEAR_AHEAD, strtotime('-3 months', $einde));
    $this->assertSame($huidig, $ruim, 'Mid-year the period is not the current fiscal year.');

    // Four weeks out is still more than the three week lead.
    $net = $resolve->invoke($handler, $handler::FISCAL_YEAR_AHEAD, strtotime('-4 weeks', $einde));
    $this->assertSame($huidig, $net, 'Four weeks before the end it already looks ahead.');

    // Within three weeks of the end: next season.
    $dichtbij = $resolve->invoke($handler, $handler::FISCAL_YEAR_AHEAD, strtotime('-1 week', $einde));
    $this->assertSame($volgend, $dichtbij, 'Within three weeks of the end it does not look ahead.');
  }

  /**
   * Tests that the own period moves on once the season's last event is over.
   *
   * until_eventend.fiscal_year is the current fiscal year until the last event
   * of the configured types that starts in it has ended, and the next fiscal
   * year from then on. Events are created inside the real current fiscal year,
   * measured from its own start, so the test does not depend on the date.
   */
  /**
   * The period FROM_LAST_EVENTEND starts when the last finished event ended.
   */
  public function testFromLastEventEndStartsAtLastFinishedEvent() {
    $view = Views::getView('test_view');
    $view->setDisplay();
    $handler = $this->getFilterHandler($view, ['type' => 'civicrm_relative', 'relative' => 'this.year'], '=');
    $resolve = new \ReflectionMethod($handler, 'resolveFromLastEventEnd');
    $resolve->setAccessible(TRUE);

    \Civi::settings()->set('fiscalYearStart', ['M' => 11, 'd' => 1]);
    \CRM_Core_Config::singleton(TRUE, TRUE);
    $huidig = \CRM_Utils_Date::getFromTo('this.fiscal_year');

    // Without any finished event of the type: this fiscal year.
    $this->assertSame($huidig, $resolve->invoke($handler, time(), [998]), 'Without a finished event it does not fall back to this fiscal year.');

    // Two camps of type 1, one ending 100 days ago and one 10 days ago; a later activity of type 2.
    $nu = time();
    foreach ([[1, '-106 days', '-100 days'], [1, '-16 days', '-10 days'], [2, '-5 days', '-2 days']] as [$type, $start, $einde]) {
      \Civi\Api4\Event::create(FALSE)->setValues([
        'title' => "Test $type $einde",
        'event_type_id' => $type,
        'start_date' => date('Y-m-d H:i:s', strtotime($start, $nu)),
        'end_date' => date('Y-m-d H:i:s', strtotime($einde, $nu)),
        'is_active' => TRUE,
      ])->execute();
    }

    // Type 1 only: from the end of the most recent finished camp, open ended.
    [$van, $tot] = $resolve->invoke($handler, $nu, [1]);
    $this->assertSame(date('YmdHis', strtotime('-10 days', $nu)), $van, 'The period does not start at the end of the last finished camp.');
    $this->assertNull($tot, 'The period is not open ended.');
    // A camp that has not ended yet does not count.
    $this->assertSame(date('YmdHis', strtotime('-100 days', $nu)), $resolve->invoke($handler, strtotime('-50 days', $nu), [1])[0], 'An event that had not ended yet was counted.');
    // Counting type 2 too, the later activity moves the start.
    $this->assertSame(date('YmdHis', strtotime('-2 days', $nu)), $resolve->invoke($handler, $nu, [1, 2])[0], 'A later finished event of a counted type did not move the start.');
  }

  /**
   * FROM_PREV_EVENTEND starts at the end of last year's events.
   */
  public function testFromPrevEventEndStartsOneSeasonEarlier() {
    $view = Views::getView('test_view');
    $view->setDisplay();
    $handler = $this->getFilterHandler($view, ['type' => 'civicrm_relative', 'relative' => 'this.year'], '=');
    $resolve = new \ReflectionMethod($handler, 'resolveFromPrevEventEnd');
    $resolve->setAccessible(TRUE);
    $nu = mktime(12, 0, 0, 12, 8, (int) date('Y'));
    $jaar = (int) date('Y', $nu);
    // Camps (type 1) ending in July of this year and of last year.
    foreach ([[$jaar, 31], [$jaar - 1, 30]] as [$j, $dag]) {
      \Civi\Api4\Event::create(FALSE)->setValues([
        'title' => "Kamp $j", 'event_type_id' => 1,
        'start_date' => "$j-07-24 15:00:00", 'end_date' => "$j-07-$dag 18:45:00", 'is_active' => TRUE,
      ])->execute();
    }
    [$van, $tot] = $resolve->invoke($handler, $nu, [1]);
    $this->assertSame(($jaar - 1) . '0730184500', $van, 'The period does not start at the end of last year\'s camps.');
    $this->assertNull($tot, 'The period is not open ended.');
    // Without any event of the type it falls back like FROM_LAST_EVENTEND: this fiscal year.
    \Civi::settings()->set('fiscalYearStart', ['M' => 11, 'd' => 1]);
    \CRM_Core_Config::singleton(TRUE, TRUE);
    $this->assertSame(\CRM_Utils_Date::getFromTo('this.fiscal_year'), $resolve->invoke($handler, $nu, [999]), 'Without events it does not fall back to this fiscal year.');
  }

  public function testUntilEventEndSwitchesAfterLastEvent() {
    $view = Views::getView('test_view');
    $view->setDisplay();
    $handler = $this->getFilterHandler($view, ['type' => 'civicrm_relative', 'relative' => 'this.year'], '=');
    $resolve = new \ReflectionMethod($handler, 'resolveUntilEventEnd');
    $resolve->setAccessible(TRUE);

    \Civi::settings()->set('fiscalYearStart', ['M' => 11, 'd' => 1]);
    \CRM_Core_Config::singleton(TRUE, TRUE);
    $huidig = \CRM_Utils_Date::getFromTo('this.fiscal_year');
    $volgend = \CRM_Utils_Date::getFromTo('next.fiscal_year');
    $begin = \DateTime::createFromFormat('YmdHis', $huidig[0])->getTimestamp();

    // Without any event the season cannot have ended: the current year.
    $this->assertSame($huidig, $resolve->invoke($handler, strtotime('+10 months', $begin), [999]), 'Without events it does not stay in the current fiscal year.');

    // A "camp" of type 1 and a later activity of type 2, both in this year.
    $kampStart = strtotime('+8 months', $begin);
    $kampEinde = strtotime('+6 days', $kampStart);
    $laterEinde = strtotime('+30 days', $kampStart);
    foreach ([[1, $kampStart, $kampEinde], [2, strtotime('+20 days', $kampStart), $laterEinde]] as [$type, $start, $einde]) {
      \Civi\Api4\Event::create(FALSE)->setValues([
        'title' => "Test $type",
        'event_type_id' => $type,
        'start_date' => date('Y-m-d H:i:s', $start),
        'end_date' => date('Y-m-d H:i:s', $einde),
        'is_active' => TRUE,
      ])->execute();
    }

    // Counting only type 1: current year until the camp ends, next year after.
    $this->assertSame($huidig, $resolve->invoke($handler, strtotime('-1 day', $kampEinde), [1]), 'Before the last camp ends it already moved on.');
    $this->assertSame($volgend, $resolve->invoke($handler, strtotime('+1 day', $kampEinde), [1]), 'After the last camp ended it did not move on.');
    // Counting type 2 too, the later activity keeps the current year.
    $this->assertSame($huidig, $resolve->invoke($handler, strtotime('+1 day', $kampEinde), [1, 2]), 'A later event of a counted type did not keep the current year.');
    $this->assertSame($volgend, $resolve->invoke($handler, strtotime('+1 day', $laterEinde), [1, 2]), 'After every counted event ended it did not move on.');
    // No types configured counts every active event.
    $this->assertSame($huidig, $resolve->invoke($handler, strtotime('+1 day', $kampEinde), []), 'An empty type list did not count every event.');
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
   * Tests the exposed period list: own labels, configured order, no "any".
   */
  public function testExposedListUsesOwnLabelsAndOrder() {
    $view = Views::getView('test_view');
    $view->setDisplay();
    $handler = $this->getFilterHandler($view, ['type' => 'civicrm_relative', 'relative' => 'this.fiscal_year'], '=');
    // A period CiviCRM does not know is left out rather than offered.
    $handler->options['relative_list'] = ['this.fiscal_year', 'previous.fiscal_year', 'bestaat.niet', 'previous_before.fiscal_year'];
    $handler->options['relative_labels'] = "this.fiscal_year|Dit jaar\r\nprevious.fiscal_year | Vorig jaar\nkapot zonder streep\nprevious_before.fiscal_year|Eervorig jaar";

    $method = new \ReflectionMethod($handler, 'getExposedRelativeDateOptions');
    $method->setAccessible(TRUE);
    $this->assertSame([
      'this.fiscal_year' => 'Dit jaar',
      'previous.fiscal_year' => 'Vorig jaar',
      'previous_before.fiscal_year' => 'Eervorig jaar',
    ], $method->invoke($handler));

    // The configured period stays available even when it is left out of the
    // list, and a period without an own label keeps CiviCRM's.
    $handler->options['relative_list'] = ['previous.fiscal_year'];
    $handler->options['relative_labels'] = '';
    $options = $method->invoke($handler);
    $this->assertSame(['this.fiscal_year', 'previous.fiscal_year'], array_keys($options));
    $this->assertNotSame('', $options['previous.fiscal_year']);

    // Exposed, the select offers no empty choice and shows the configured
    // period when the request carries an empty value - which is what Views
    // puts in the input of every exposed filter that was not submitted.
    $handler->options['exposed'] = TRUE;
    $handler->options['expose']['identifier'] = 'periode';
    $handler->options['relative_list'] = ['this.fiscal_year', 'previous.fiscal_year'];
    $value_form = new \ReflectionMethod($handler, 'valueForm');
    $value_form->setAccessible(TRUE);
    foreach (['', 'All'] as $leeg) {
      $form = [];
      $form_state = new FormState();
      $form_state->set('exposed', TRUE);
      $form_state->setUserInput(['periode' => $leeg]);
      $value_form->invokeArgs($handler, [&$form, $form_state]);
      $this->assertArrayNotHasKey('#empty_option', $form['value']);
      $this->assertSame('this.fiscal_year', $form_state->getUserInput()['periode']);
    }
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
