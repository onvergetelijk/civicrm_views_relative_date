<?php

namespace Drupal\civicrm_views_relative_date\Hook;

use Drupal\civicrm_entity\Entity\CivicrmEntity;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Wijst de relatieve datumfilters toe aan de CiviCRM-datumvelden.
 */
class ViewsHooks {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * Implements hook_views_data_alter().
   *
   * CiviCRM-datumvelden komen bij Views binnen via twee routes: custom fields
   * krijgen het datumfilter van civicrm_entity, de overige datumvelden zijn
   * datetime-velden en krijgen dat filter van core. Beide worden hier vervangen
   * door de subklasse uit deze module. Die voegt alleen een waardetype toe, dus
   * bestaande weergaven blijven zich hetzelfde gedragen.
   */
  #[Hook('views_data_alter')]
  public function viewsDataAlter(array &$data): void {
    $vervanging = [
      'civicrm_entity_date' => 'civicrm_relative_date',
      'datetime' => 'civicrm_relative_datetime',
    ];

    $basistabellen = [];
    foreach ($this->entityTypeManager->getDefinitions() as $entity_type) {
      if (is_a($entity_type->getClass(), CivicrmEntity::class, TRUE) && $entity_type->getBaseTable()) {
        $basistabellen[$entity_type->getBaseTable()] = TRUE;
      }
    }

    foreach ($data as $tabel => &$velden) {
      // De custom-field-tabellen zijn geen entity-basistabel, maar horen wel
      // bij CiviCRM en dragen eigen datumvelden.
      if (!isset($basistabellen[$tabel]) && !str_starts_with((string) $tabel, 'civicrm_value_')) {
        continue;
      }
      foreach ($velden as $veld => &$definitie) {
        if ($veld === 'table' || !is_array($definitie)) {
          continue;
        }
        $huidig = $definitie['filter']['id'] ?? '';
        if (isset($vervanging[$huidig])) {
          $definitie['filter']['id'] = $vervanging[$huidig];
        }
      }
    }
  }

}
