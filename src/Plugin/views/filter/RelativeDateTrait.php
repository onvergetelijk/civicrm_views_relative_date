<?php

namespace Drupal\civicrm_views_relative_date\Plugin\views\filter;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\OptGroup;

/**
 * Lets a Views date filter compare against a relative period from CiviCRM.
 *
 * Views date filters can compare against a fixed date or an offset from now.
 * An offset slides along with the day, so a view that wants "the current
 * fiscal year" has to approximate it with something like -4/+8 months, which
 * covers two fiscal years around the turn of the year.
 *
 * CiviCRM already maintains a list of periods in the "relative_date_filters"
 * option group and resolves them with CRM_Utils_Date::getFromTo(), honouring
 * the "fiscalYearStart" setting. That is the same list its own search forms
 * and APIv4 use. This trait offers that list as a third value type, so a site
 * whose fiscal year does not start in January gets the right window without
 * any date arithmetic in the view, and keeps getting it when that setting
 * changes.
 *
 * A class using this trait provides ::formatRelativeDate() and
 * ::formatRelativeField(), which turn a date and a column into expressions the
 * query can compare.
 */
trait RelativeDateTrait {

  /**
   * Value type for a relative period taken from CiviCRM.
   */
  const RELATIVE_TYPE = 'civicrm_relative';

  /**
   * The CiviCRM option group holding the relative periods.
   */
  const RELATIVE_OPTION_GROUP = 'relative_date_filters';

  /**
   * Own period: the fiscal year that will be current three weeks from now.
   *
   * Until three weeks before the fiscal year ends this is the current fiscal
   * year, after that the next one. A block about "this year's camp" thus makes
   * way for next season before the year turns, instead of showing last summer
   * until the very last day (Richard, 13-10-2026). CiviCRM has no such term,
   * so this module resolves it itself from this.fiscal_year and
   * next.fiscal_year; the fiscalYearStart setting stays leading.
   */
  const FISCAL_YEAR_AHEAD = 'ahead_3_weeks.fiscal_year';

  /**
   * How far ahead FISCAL_YEAR_AHEAD looks.
   */
  const FISCAL_YEAR_AHEAD_LEAD = '+3 weeks';

  /**
   * Own period: this fiscal year until its last event has ended.
   *
   * The current fiscal year, until the last event that starts in it has ended;
   * from then on the next fiscal year. A list about "this season's camps" thus
   * keeps the whole season while it runs - also the week that is already over -
   * and makes way for next season the day after the last camp, instead of on
   * the first of November or after a fixed number of weeks (Richard,
   * 08-12-2026). Which events count is set per filter in 'eventend_types'; an
   * empty list counts every active event. Resolved by this module from
   * this.fiscal_year and next.fiscal_year, so fiscalYearStart stays leading.
   */
  const FISCAL_YEAR_UNTIL_EVENTEND = 'until_eventend.fiscal_year';

  /**
   * Own period: from the end of the last finished event until now.
   *
   * Starts the moment the most recent event of the configured types ended and
   * stays open towards the future. For recruitment this is "the new season":
   * interest shown after the last summer camp counts for next summer, even
   * when it came in before the fiscal year changes on the first of November
   * (Richard, 08-12-2026). With the operator "=" a filter keeps everything since
   * that moment, with "!=" everything before it. Which events count is set per
   * filter in 'eventend_types', as for FISCAL_YEAR_UNTIL_EVENTEND. Without any
   * finished event it falls back to this.fiscal_year.
   */
  const FROM_LAST_EVENTEND = 'fromlast_eventend.fiscal_year';

  /**
   * Own period: this season and the previous one.
   *
   * Like FROM_LAST_EVENTEND, but starting one season earlier: at the end of the
   * last event of the configured types in the calendar year before the last
   * finished one. For follow-up lists that should keep last season's leads in
   * view (Richard, 08-12-2026: "niet bij dit seizoen trekken maar wel meenemen in
   * opvolging"). Without such an earlier event it equals FROM_LAST_EVENTEND.
   */
  const FROM_PREV_EVENTEND = 'fromprev_eventend.fiscal_year';

  /**
   * The CiviCRM service.
   *
   * @var \Drupal\civicrm\Civicrm
   */
  protected $civicrm;

  /**
   * Statically cached period options, keyed by CiviCRM term.
   *
   * @var array|null
   */
  protected $relativeDateOptions;

  /**
   * Turns a date into an expression to compare the column against.
   *
   * @param string $date
   *   A date as 'Y-m-d H:i:s'.
   *
   * @return string
   *   An expression, quoted and formatted like the column is.
   */
  abstract protected function formatRelativeDate($date);

  /**
   * Formats the column for comparison, the way the filter normally does.
   *
   * @param string $field
   *   The column.
   *
   * @return string
   *   The formatted column.
   */
  abstract protected function formatRelativeField($field);

  /**
   * Adds the relative period as a third value type to the filter form.
   */
  protected function relativeDateValueForm(&$form, FormStateInterface $form_state) {
    $options = $this->getRelativeDateOptions();
    if (!$options) {
      // CiviCRM is unavailable or the option group is empty. Leave the form as
      // Views built it, so the filter keeps behaving as it always did.
      return;
    }

    $exposed = $form_state->get('exposed');
    $element = [
      '#type' => 'select',
      '#title' => $this->t('Relative period'),
      '#options' => $options,
      '#default_value' => $this->value['relative'] ?? '',
    ];
    // An empty option is needed on both sides. Views seeds an exposed filter
    // with an empty value when the request carries no parameter for it, and a
    // value outside #options fails form validation - which drops the entire
    // exposed form, and with it this condition, leaving the view showing
    // everything instead of one period.
    $element['#empty_option'] = $exposed ? $this->t('- Any period -') : $this->t('- Select -');

    if (!$exposed) {
      $form['value']['type']['#options'][static::RELATIVE_TYPE] = $this->t('A relative period defined in CiviCRM, such as "@example1" or "@example2"', [
        '@example1' => 'this.fiscal_year',
        '@example2' => 'previous.month',
      ]);
      $form['value']['relative'] = $element + [
        '#states' => [
          'visible' => [
            ':input[name="options[value][type]"]' => ['value' => static::RELATIVE_TYPE],
          ],
        ],
      ];

      // The free text fields are meaningless for a relative period, so hide
      // them for that type. Every entry in #states['visible'] is a set of
      // conditions that must all hold, so the type is added to each of the
      // entries Views already created for the operator.
      foreach (['value', 'min', 'max'] as $key) {
        if (!isset($form['value'][$key]['#states']['visible'])) {
          continue;
        }
        foreach ($form['value'][$key]['#states']['visible'] as &$condition) {
          $condition[':input[name="options[value][type]"]'] = ['!value' => static::RELATIVE_TYPE];
        }
        unset($condition);
      }

      // The event types that close the season, only relevant for the own
      // periods FISCAL_YEAR_UNTIL_EVENTEND and FROM_LAST_EVENTEND.
      $types = $this->getEventTypeOptions();
      if ($types) {
        $form['eventend_types'] = [
          '#type' => 'select',
          '#title' => $this->t('Event types that end the season'),
          '#description' => $this->t('For "@until": the period moves on to the next fiscal year once the last event of these types that starts in the current fiscal year has ended. For "@from": the period starts when the last finished event of these types ended. Selecting none counts every active event.', ['@until' => static::FISCAL_YEAR_UNTIL_EVENTEND, '@from' => static::FROM_LAST_EVENTEND]),
          '#options' => $types,
          '#multiple' => TRUE,
          '#size' => min(10, count($types)),
          '#parents' => ['options', 'eventend_types'],
          '#default_value' => $this->options['eventend_types'] ?? [],
          '#states' => [
            'visible' => [
              [
                ':input[name="options[value][type]"]' => ['value' => static::RELATIVE_TYPE],
                ':input[name="options[value][relative]"]' => ['value' => static::FISCAL_YEAR_UNTIL_EVENTEND],
              ],
              'or',
              [
                ':input[name="options[value][type]"]' => ['value' => static::RELATIVE_TYPE],
                ':input[name="options[value][relative]"]' => ['value' => static::FROM_LAST_EVENTEND],
              ],
              'or',
              [
                ':input[name="options[value][type]"]' => ['value' => static::RELATIVE_TYPE],
                ':input[name="options[value][relative]"]' => ['value' => static::FROM_PREV_EVENTEND],
              ],
            ],
          ],
        ];
      }
    }
    elseif ($this->isRelativeDate()) {
      // Exposed: offer the list of periods instead of a free text field. The
      // operator keeps working, so "is greater than - this fiscal year" shows
      // everything after the current fiscal year ends.
      $identifier = $this->options['expose']['identifier'];
      $element['#options'] = $this->getExposedRelativeDateOptions();
      // With a configured period the empty choice is never what is applied:
      // ::acceptRelativeDateInput() falls back to that period. Offering it
      // showed "- Any period -" while the view filtered on the default.
      if (($this->options['value']['relative'] ?? '') !== '') {
        unset($element['#empty_option']);
      }
      $form['value'] = $element + ['#title' => ''];

      // Seed the input with the configured period, but never with a value that
      // is not in #options: Views prepends its own "- Any -" entry with the key
      // "All", and anything outside the list fails form validation. That would
      // drop the entire exposed form, and with it this condition - leaving the
      // view showing everything instead of one season. Views itself fills the
      // input of every exposed filter with an empty string when the request
      // has none, so an empty string and "All" count as unset too.
      $user_input = $form_state->getUserInput();
      $invoer = $user_input[$identifier] ?? NULL;
      if ($invoer === NULL || $invoer === '' || $invoer === 'All') {
        $periode = $this->value['relative'] ?? ($this->options['value']['relative'] ?? '');
        $keuzes = OptGroup::flattenOptions($element['#options']);
        $user_input[$identifier] = isset($keuzes[$periode]) ? $periode : 'All';
        $form_state->setUserInput($user_input);
      }
    }
  }

  /**
   * Adds the period list settings to the filter options.
   */
  protected function relativeDateDefineOptions(array &$options) {
    // The relative period is stored next to the existing value keys, so that
    // switching the value type back and forth keeps what was entered before.
    $options['value']['contains']['relative']['default'] = '';
    // Stored as a filter option rather than under 'expose': Views defines the
    // expose mapping inline, so there is no schema type to extend there. An
    // empty list means every period is available, which keeps a separate
    // on/off switch - and the invalid combination of "on" with an empty list -
    // out of the configuration.
    $options['relative_list'] = ['default' => []];
    // Own labels for the periods shown to visitors, one "period|label" per
    // line. CiviCRM's labels are shared by every search form and partly
    // untranslated ("Year prior to previous fiscal year"), and Better Exposed
    // Filters cannot rewrite them because a date filter sits in a wrapper.
    $options['relative_labels'] = ['default' => ''];
    // The event types whose last end closes the season for
    // FISCAL_YEAR_UNTIL_EVENTEND. Per filter, because a list of summer camps
    // and a list of all activities end their season at different moments.
    $options['eventend_types'] = ['default' => []];
  }

  /**
   * Lets the administrator narrow the period list shown to visitors.
   *
   * The full option group holds dozens of periods, which is far too many for a
   * public form. This mirrors what Views already offers for operators: tick a
   * box and pick the handful that make sense for this view, for instance the
   * current, previous and next fiscal year.
   */
  protected function relativeDateExposeForm(&$form, FormStateInterface $form_state) {
    $options = $this->getRelativeDateOptions();
    if (!$options) {
      return;
    }
    $form['expose']['relative_list'] = [
      '#type' => 'select',
      '#title' => $this->t('Restrict periods to'),
      '#parents' => ['options', 'relative_list'],
      '#default_value' => $this->options['relative_list'] ?? [],
      '#options' => $options,
      '#multiple' => TRUE,
      '#size' => 10,
      '#description' => $this->t('The only periods presented to the user will be the ones selected here. Selecting none will make all of them available.'),
      '#states' => [
        'visible' => [
          ':input[name="options[value][type]"]' => ['value' => static::RELATIVE_TYPE],
        ],
      ],
    ];
    $form['expose']['relative_labels'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Period labels'),
      '#parents' => ['options', 'relative_labels'],
      '#default_value' => $this->options['relative_labels'] ?? '',
      '#rows' => 4,
      '#description' => $this->t('One "period|label" per line, for instance "this.fiscal_year|This year". Periods without a line keep the label from CiviCRM.'),
      '#states' => [
        'visible' => [
          ':input[name="options[value][type]"]' => ['value' => static::RELATIVE_TYPE],
        ],
      ],
    ];
  }

  /**
   * The own labels for periods, keyed by period.
   *
   * @return string[]
   *   Labels keyed by period; empty when none are configured.
   */
  protected function getRelativeDateLabels() {
    $labels = [];
    foreach (preg_split('/\R/', (string) ($this->options['relative_labels'] ?? '')) as $line) {
      if (!str_contains($line, '|')) {
        continue;
      }
      [$period, $label] = array_map('trim', explode('|', $line, 2));
      if ($period !== '' && $label !== '') {
        $labels[$period] = $label;
      }
    }
    return $labels;
  }

  /**
   * The periods to offer, narrowed down to what the exposed filter allows.
   *
   * A restricted list is returned flat and in the configured order: a handful
   * of periods reads better as "this year, last year, ever" than sorted per
   * unit under a group heading. Own labels replace CiviCRM's.
   *
   * @return array
   *   Select options, grouped by unit when the list is not restricted.
   */
  protected function getExposedRelativeDateOptions() {
    $options = $this->getRelativeDateOptions();
    $labels = $this->getRelativeDateLabels();
    $toegestaan = array_values(array_filter((array) ($this->options['relative_list'] ?? [])));
    if (!$toegestaan) {
      // Nothing picked means no restriction, same as Views does for operators.
      foreach ($options as $groep => $keuzes) {
        foreach (array_keys($keuzes) as $term) {
          if (isset($labels[$term])) {
            $options[$groep][$term] = $labels[$term];
          }
        }
      }
      return $options;
    }
    // Keep the configured period itself available, so a default that is no
    // longer in the list cannot silently stop working.
    $huidig = $this->options['value']['relative'] ?? '';
    if ($huidig !== '' && !in_array($huidig, $toegestaan, TRUE)) {
      array_unshift($toegestaan, $huidig);
    }
    $flat = OptGroup::flattenOptions($options);
    $uit = [];
    foreach ($toegestaan as $term) {
      // A period that CiviCRM no longer knows (or that resolves to nothing,
      // see ::getRelativeDateOptions()) is not offered.
      if (isset($flat[$term])) {
        $uit[$term] = $labels[$term] ?? $flat[$term];
      }
    }

    return $uit;
  }

  /**
   * Reads the exposed input for a relative period.
   *
   * @return bool
   *   Whether the filter should be applied.
   */
  protected function acceptRelativeDateInput($input) {
    $identifier = $this->options['expose']['identifier'];
    $value = $input[$identifier] ?? NULL;
    if (is_array($value)) {
      $value = $value['relative'] ?? NULL;
    }
    if ($value === NULL || $value === '' || $value === 'All') {
      // Nothing picked: the configured period keeps applying, the same way the
      // "offset" type applies its configured offset when the form was not
      // submitted. That keeps a seasonal list showing its season instead of
      // silently widening to everything.
      $value = $this->options['value']['relative'] ?? '';
    }
    $this->value['type'] = static::RELATIVE_TYPE;
    $this->value['relative'] = $value;

    return $value !== '';
  }

  /**
   * The admin summary for a relative period.
   *
   * @return string
   *   The summary.
   */
  protected function relativeDateAdminSummary() {
    $options = OptGroup::flattenOptions($this->getRelativeDateOptions());
    $period = $this->value['relative'] ?? '';

    return $this->operator . ' ' . ($options[$period] ?? $period);
  }

  /**
   * Adds the condition for a "between" operator on a relative period.
   *
   * @param string $field
   *   The column.
   * @param array $boundaries
   *   The [from, to] pair, either of which may be NULL.
   */
  protected function relativeDateOpBetween($field, array $boundaries) {
    [$from, $to] = $boundaries;
    $field = $this->formatRelativeField($field);
    $negate = $this->operator === 'not between';

    if ($from !== NULL && $to !== NULL) {
      $operator = $negate ? 'NOT BETWEEN' : 'BETWEEN';
      $this->query->addWhereExpression($this->options['group'], "$field $operator $from AND $to");
    }
    elseif ($from !== NULL) {
      // An open ended period, for instance "greater than 2 years ago".
      $this->query->addWhereExpression($this->options['group'], $negate ? "$field < $from" : "$field >= $from");
    }
    else {
      $this->query->addWhereExpression($this->options['group'], $negate ? "$field > $to" : "$field <= $to");
    }
  }

  /**
   * Adds the condition for a single value operator on a relative period.
   *
   * @param string $field
   *   The column.
   * @param array $boundaries
   *   The [from, to] pair, either of which may be NULL.
   */
  protected function relativeDateOpSimple($field, array $boundaries) {
    [$from, $to] = $boundaries;
    $field = $this->formatRelativeField($field);

    // The comparison operators are measured against the boundary they point
    // at, so "< this fiscal year" is everything before the fiscal year starts
    // and "<=" everything up to the moment it ends.
    switch ($this->operator) {
      case '<':
      case '>=':
        $boundary = $from ?? $to;
        $this->query->addWhereExpression($this->options['group'], "$field $this->operator $boundary");
        return;

      case '>':
      case '<=':
        $boundary = $to ?? $from;
        $this->query->addWhereExpression($this->options['group'], "$field $this->operator $boundary");
        return;
    }

    // What is left is "=" and "!=", which for a period mean "falls inside it"
    // and "falls outside it".
    $negate = $this->operator === '!=';
    if ($from !== NULL && $to !== NULL) {
      $operator = $negate ? 'NOT BETWEEN' : 'BETWEEN';
      $this->query->addWhereExpression($this->options['group'], "$field $operator $from AND $to");
    }
    elseif ($from !== NULL) {
      $this->query->addWhereExpression($this->options['group'], $negate ? "$field < $from" : "$field >= $from");
    }
    else {
      $this->query->addWhereExpression($this->options['group'], $negate ? "$field > $to" : "$field <= $to");
    }
  }

  /**
   * The cache contexts a relative period adds.
   *
   * @return string[]
   *   The cache contexts.
   */
  protected function relativeDateCacheContexts() {
    return $this->isRelativeDate() ? ['civicrm_date'] : [];
  }

  /**
   * Shows nothing when a configured period cannot be resolved.
   *
   * Dropping the condition would silently widen the view to every period, and
   * nobody notices a list that is too long - a visibly empty list is safer
   * than one that quietly shows the wrong season.
   *
   * @param string $field
   *   The column, for the log message.
   *
   * @return bool
   *   TRUE when the caller should stop; FALSE to carry on as a normal filter.
   */
  protected function relativeDateFailClosed($field) {
    if (!$this->isRelativeDate()) {
      return FALSE;
    }
    $this->query->addWhereExpression($this->options['group'], '1 = 0');
    \Drupal::logger('civicrm_views_relative_date')->error(
      'The relative period %period on filter %field is unknown to CiviCRM or resolves to no date range, so the view shows nothing until this is corrected.',
      [
        '%period' => $this->value['relative'] ?? '',
        '%field' => $field,
      ]
    );

    return TRUE;
  }

  /**
   * Whether this filter is configured to use a relative CiviCRM period.
   *
   * @return bool
   *   TRUE when the value type is a relative period.
   */
  protected function isRelativeDate() {
    if ($this->isAGroup() && is_array($this->group_info)) {
      return ($this->group_info['type'] ?? '') === static::RELATIVE_TYPE;
    }

    return ($this->value['type'] ?? $this->options['value']['type'] ?? '') === static::RELATIVE_TYPE;
  }

  /**
   * The boundaries of the configured relative period, ready for the query.
   *
   * @return array|null
   *   A [from, to] pair of formatted expressions, either of which may be NULL
   *   for an open ended period; NULL when this filter does not use a relative
   *   period or CiviCRM cannot resolve it.
   */
  protected function getRelativeDateBoundaries() {
    if (!$this->isRelativeDate()) {
      return NULL;
    }
    $period = $this->value['relative'] ?? '';
    if ($period === '' || !$this->initializeCivicrm()) {
      return NULL;
    }

    [$from, $to] = $this->resolvePeriod($period);
    $from = $this->parseCivicrmDate($from);
    $to = $this->parseCivicrmDate($to);
    if ($from === NULL && $to === NULL) {
      return NULL;
    }

    return [
      $from === NULL ? NULL : $this->formatRelativeDate($from),
      $to === NULL ? NULL : $this->formatRelativeDate($to),
    ];
  }

  /**
   * Resolves a period term to CiviCRM's [from, to] stamps.
   *
   * Every term goes to CRM_Utils_Date::getFromTo(), except FISCAL_YEAR_AHEAD:
   * that is this.fiscal_year, unless it ends before FISCAL_YEAR_AHEAD_LEAD
   * from now, then next.fiscal_year.
   *
   * @param string $period
   *   A CiviCRM relative date term, or FISCAL_YEAR_AHEAD.
   * @param int|null $now
   *   The moment to resolve against; NULL for now. For tests.
   *
   * @return array
   *   A [from, to] pair as returned by CRM_Utils_Date::getFromTo().
   */
  protected function resolvePeriod($period, $now = NULL) {
    if ($period === static::FISCAL_YEAR_UNTIL_EVENTEND) {
      return $this->resolveUntilEventEnd($now);
    }
    if ($period === static::FROM_LAST_EVENTEND) {
      return $this->resolveFromLastEventEnd($now);
    }
    if ($period === static::FROM_PREV_EVENTEND) {
      return $this->resolveFromPrevEventEnd($now);
    }
    if ($period !== static::FISCAL_YEAR_AHEAD) {
      return \CRM_Utils_Date::getFromTo($period);
    }
    $now = $now ?? \Drupal::time()->getRequestTime();
    [$from, $to] = \CRM_Utils_Date::getFromTo('this.fiscal_year');
    $einde = $this->parseCivicrmDate($to);
    if ($einde !== NULL && strtotime(static::FISCAL_YEAR_AHEAD_LEAD, $now) > strtotime($einde)) {
      return \CRM_Utils_Date::getFromTo('next.fiscal_year');
    }

    return [$from, $to];
  }

  /**
   * Resolves FISCAL_YEAR_UNTIL_EVENTEND.
   *
   * This fiscal year, unless the last event of the configured types that
   * starts in it has already ended: then the next fiscal year. Without such
   * events (none created yet) it stays the current fiscal year.
   *
   * @param int|null $now
   *   The moment to resolve against; NULL for now. For tests.
   * @param array|null $types
   *   Event type ids; NULL for this filter's 'eventend_types'. For tests.
   *
   * @return array
   *   A [from, to] pair as returned by CRM_Utils_Date::getFromTo().
   */
  protected function resolveUntilEventEnd($now = NULL, $types = NULL) {
    $now = $now ?? \Drupal::time()->getRequestTime();
    [$from, $to] = \CRM_Utils_Date::getFromTo('this.fiscal_year');
    $van = $this->parseCivicrmDate($from);
    $tot = $this->parseCivicrmDate($to);
    if ($van === NULL || $tot === NULL) {
      return [$from, $to];
    }
    $types = array_values(array_filter(array_map('intval', (array) ($types ?? ($this->options['eventend_types'] ?? [])))));
    $sql = 'SELECT MAX(COALESCE(end_date, start_date)) FROM civicrm_event
      WHERE is_template = 0 AND is_active = 1 AND start_date BETWEEN %1 AND %2';
    $params = [1 => [$van, 'String'], 2 => [$tot, 'String']];
    if ($types) {
      $sql .= ' AND event_type_id IN (' . implode(',', $types) . ')';
    }
    $laatste = \CRM_Core_DAO::singleValueQuery($sql, $params);
    if ($laatste && $now > strtotime((string) $laatste)) {
      return \CRM_Utils_Date::getFromTo('next.fiscal_year');
    }

    return [$from, $to];
  }

  /**
   * Resolves FROM_LAST_EVENTEND.
   *
   * From the end of the most recent event of the configured types that has
   * already finished, open-ended. Without such an event: this.fiscal_year.
   *
   * @param int|null $now
   *   The moment to resolve against; NULL for now. For tests.
   * @param array|null $types
   *   Event type ids; NULL for this filter's 'eventend_types'. For tests.
   *
   * @return array
   *   A [from, to] pair like CRM_Utils_Date::getFromTo(); 'to' is NULL.
   */
  protected function resolveFromLastEventEnd($now = NULL, $types = NULL) {
    $now = $now ?? \Drupal::time()->getRequestTime();
    $types = array_values(array_filter(array_map('intval', (array) ($types ?? ($this->options['eventend_types'] ?? [])))));
    $sql = 'SELECT MAX(COALESCE(end_date, start_date)) FROM civicrm_event
      WHERE is_template = 0 AND is_active = 1 AND COALESCE(end_date, start_date) < %1';
    $params = [1 => [date('Y-m-d H:i:s', $now), 'String']];
    if ($types) {
      $sql .= ' AND event_type_id IN (' . implode(',', $types) . ')';
    }
    $laatste = \CRM_Core_DAO::singleValueQuery($sql, $params);
    if (!$laatste) {
      return \CRM_Utils_Date::getFromTo('this.fiscal_year');
    }

    return [date('YmdHis', strtotime((string) $laatste)), NULL];
  }

  /**
   * Resolves FROM_PREV_EVENTEND.
   *
   * From the end of the last event of the configured types in the calendar year
   * before the year of the last finished event, open-ended. Falls back to
   * FROM_LAST_EVENTEND.
   *
   * @param int|null $now
   *   The moment to resolve against; NULL for now. For tests.
   * @param array|null $types
   *   Event type ids; NULL for this filter's 'eventend_types'. For tests.
   *
   * @return array
   *   A [from, to] pair like CRM_Utils_Date::getFromTo(); 'to' is NULL.
   */
  protected function resolveFromPrevEventEnd($now = NULL, $types = NULL) {
    $laatste = $this->resolveFromLastEventEnd($now, $types);
    $van = $this->parseCivicrmDate($laatste[0] ?? NULL);
    if ($van === NULL || ($laatste[1] ?? NULL) !== NULL) {
      return $laatste;
    }
    $types = array_values(array_filter(array_map('intval', (array) ($types ?? ($this->options['eventend_types'] ?? [])))));
    $sql = 'SELECT MAX(COALESCE(end_date, start_date)) FROM civicrm_event
      WHERE is_template = 0 AND is_active = 1 AND YEAR(COALESCE(end_date, start_date)) < %1';
    $params = [1 => [(int) substr($van, 0, 4), 'Integer']];
    if ($types) {
      $sql .= ' AND event_type_id IN (' . implode(',', $types) . ')';
    }
    $vorige = \CRM_Core_DAO::singleValueQuery($sql, $params);
    if (!$vorige) {
      return $laatste;
    }

    return [date('YmdHis', strtotime((string) $vorige)), NULL];
  }

  /**
   * The CiviCRM event types, for the 'eventend_types' setting.
   *
   * @return array
   *   Labels keyed by event type id; empty when CiviCRM is unavailable.
   */
  protected function getEventTypeOptions() {
    if (!$this->initializeCivicrm()) {
      return [];
    }
    $types = [];
    foreach ((array) \CRM_Core_OptionGroup::values('event_type', FALSE, FALSE, TRUE) as $id => $label) {
      $types[(string) $id] = $label;
    }

    return $types;
  }

  /**
   * Turns a CiviCRM YmdHis stamp into a plain date string.
   *
   * @param mixed $stamp
   *   A date as returned by CRM_Utils_Date::getFromTo().
   *
   * @return string|null
   *   The date as 'Y-m-d H:i:s', or NULL when there is none.
   */
  protected function parseCivicrmDate($stamp) {
    $stamp = (string) $stamp;
    if (!preg_match('/^\d{14}$/', $stamp)) {
      return NULL;
    }

    // CiviCRM returns the stamp in its own local time and the column holds
    // local time as well, so only the separators are inserted. Going through a
    // date object would reinterpret the string in PHP's default time zone and
    // could shift it by hours.
    return sprintf('%s-%s-%s %s:%s:%s',
      substr($stamp, 0, 4),
      substr($stamp, 4, 2),
      substr($stamp, 6, 2),
      substr($stamp, 8, 2),
      substr($stamp, 10, 2),
      substr($stamp, 12, 2)
    );
  }

  /**
   * The relative periods CiviCRM currently offers, grouped by unit.
   *
   * The list is read from CiviCRM rather than hard coded, so periods an
   * administrator adds or disables are reflected here. Periods that resolve to
   * no boundary at all are left out: picking one would silently drop the
   * condition from the query.
   *
   * @return array
   *   Select options, keyed by CiviCRM term.
   */
  protected function getRelativeDateOptions() {
    if ($this->relativeDateOptions !== NULL) {
      return $this->relativeDateOptions;
    }
    $this->relativeDateOptions = [];
    if (!$this->initializeCivicrm()) {
      return $this->relativeDateOptions;
    }

    $per_unit = [];
    // De vierde parameter is $localize: zonder die vlag komt het label rauw uit
    // de database, ook als er een vertaling voor bestaat.
    foreach ((array) \CRM_Core_OptionGroup::values(static::RELATIVE_OPTION_GROUP, FALSE, FALSE, TRUE) as $term => $label) {
      [$from, $to] = \CRM_Utils_Date::getFromTo((string) $term);
      if ($this->parseCivicrmDate($from) === NULL && $this->parseCivicrmDate($to) === NULL) {
        continue;
      }
      $unit = explode('.', (string) $term, 2)[1] ?? '';
      $per_unit[$unit][(string) $term] = $label;
    }
    // The own period sits with the other fiscal years. Its label is Dutch like
    // the CiviCRM labels on this site.
    if (isset($per_unit['fiscal_year'])) {
      $per_unit['fiscal_year'][static::FISCAL_YEAR_AHEAD] = 'Dit boekjaar, vanaf 3 weken voor het einde het volgende';
      $per_unit['fiscal_year'][static::FISCAL_YEAR_UNTIL_EVENTEND] = 'Dit boekjaar tot het laatste event voorbij is, daarna het volgende';
      $per_unit['fiscal_year'][static::FROM_LAST_EVENTEND] = 'Sinds het einde van het laatste event';
      $per_unit['fiscal_year'][static::FROM_PREV_EVENTEND] = 'Dit en vorig seizoen (sinds het einde van de events van het jaar daarvoor)';
    }
    ksort($per_unit);
    foreach ($per_unit as $unit => $terms) {
      $this->relativeDateOptions[(string) ucfirst(str_replace('_', ' ', (string) $unit))] = $terms;
    }

    return $this->relativeDateOptions;
  }

  /**
   * Boots CiviCRM, if it is available at all.
   *
   * @return bool
   *   TRUE when the CiviCRM classes used here can be called.
   */
  protected function initializeCivicrm() {
    if (empty($this->civicrm)) {
      return FALSE;
    }
    $this->civicrm->initialize();

    return class_exists('\CRM_Utils_Date') && class_exists('\CRM_Core_OptionGroup');
  }

}
