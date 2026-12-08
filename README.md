# CiviCRM Views relative date

Views-datumfilters kunnen vergelijken met een vaste datum of met een
verschuiving vanaf nu ("-3 months"). Zo'n verschuiving schuift met de dag mee,
dus een weergave die "het lopende boekjaar" wil tonen moet dat benaderen met
bijvoorbeeld -4/+8 maanden — en dat bestrijkt rond de jaarwisseling twee
boekjaren tegelijk.

CiviCRM houdt die perioden zelf al bij in de optiegroep
`relative_date_filters` en rekent ze uit met `CRM_Utils_Date::getFromTo()`,
waarbij de instelling `fiscalYearStart` leidend is. Deze module biedt die lijst
aan als derde waardetype naast "date" en "offset".

## Wat het doet

- Twee filterhandlers die alleen een waardetype toevoegen en verder niets
  veranderen: `civicrm_relative_date` (erft van het datumfilter van
  civicrm_entity, voor custom fields) en `civicrm_relative_datetime` (erft van
  het datetime-filter van core, voor de overige CiviCRM-datumvelden).
- `hook_views_data_alter()` wijst die handlers toe aan CiviCRM-datumvelden.
- Bij een exposed filter kiest de bezoeker de periode uit een keuzelijst;
  `relative_list` beperkt die tot wat voor die weergave zinnig is.
- Een cachecontext op de kalenderdag, want "dit boekjaar" verandert om
  middernacht zonder dat er data wijzigt.

## Operators

Voor een periode betekenen `=` en `between` "valt erbinnen". De
vergelijkingsoperators meten tegen de grens waar ze naar wijzen: `<` is alles
vóór de periode begint, `<=` alles tot en met het einde ervan.

## Faalt dicht

Een periode die geen bereik oplevert verschijnt niet in de lijst. Een periode
die tijdens het bouwen van de query niet op te lossen is, levert een
onmogelijke voorwaarde op plus een regel in het log — in plaats van terug te
vallen op een vergelijking met "nu", waarmee de weergave stilzwijgend alles zou
tonen.

## Herkomst en mogelijke bijdrage upstream

Dit begon als een patch op civicrm_entity: het datumfilter daar kreeg een derde
waardetype, en een subklasse van het datetime-filter van core kreeg hetzelfde.
Die patch raakte 1227 regels over negen bestanden en zou bij elke update van
civicrm_entity opnieuw moeten passen.

Als losse module is dat niet nodig. De twee filterhandlers **erven** van de
bestaande filters in plaats van ze te wijzigen — de methoden die daarvoor nodig
zijn (`opBetween()`, `opSimple()`, `getFieldDateFormat()`) zijn `protected` en
dus overerfbaar. Verder wijst `hook_views_data_alter()` ze toe. Er blijft dus
niets over dat gepatcht hoeft te worden.

**Er kan later alsnog een upstream-bijdrage van komen.** Twee routes, beide nog
open:

1. *Als bijdrage aan civicrm_entity.* De code zou dan terug naar die module
   verhuizen: de trait en de cachecontext ongewijzigd, `CivicrmDate` opgaan in
   het bestaande datumfilter en `CivicrmDateTime` als nieuwe klasse. Dat is een
   grote PR voor één maintainer; een kleinere eerste stap is denkbaar met
   alleen de kant van de custom fields.
2. *Als eigen project op drupal.org.* De module is daar bewust op voorbereid:
   neutrale naam, geen aannames over onze site, Nederlandstalig commentaar maar
   Engelse interfaceteksten.

Wordt route 1 gekozen, dan is het belangrijk te weten dat de plugin-id's
(`civicrm_relative_date`, `civicrm_relative_datetime`) in bestaande weergaven
zijn vastgelegd. Views kiest zijn handler weliswaar uit de views-data en niet
uit `plugin_id`, dus een wisseling werkt vanzelf, maar het configschema wordt
wél op `plugin_id` gezocht.

## Over de labels van de perioden

De teksten in de keuzelijst komen uit `civicrm_option_value.label` van de
optiegroep, niet uit de code. Ze worden alleen vertaald wanneer je
`CRM_Core_OptionGroup::values()` met `$localize = TRUE` aanroept; deze module
doet dat. Zonder die vlag krijg je de rauwe databasewaarde, ook als er een
vertaling voor bestaat.

Van de boekjaartermen ontbreekt voor een deel nog een Nederlandse vertaling in
CiviCRM zelf, bijvoorbeeld "This and previous fiscal year" en "Year prior to
previous fiscal year". Dat is geen zaak van deze module en ook niet van de
database: die vertalingen horen thuis in de CiviCRM-vertalingen op Transifex,
waarna ze via de l10n-tar meekomen. De `.mo`-bestanden zelf zijn gegenereerd,
dus een pull request daarop heeft geen zin.

## Eigen periode: dit boekjaar, 3 weken vooruit (13-10-2026)

Naast de CiviCRM-lijst biedt de module één eigen term,
`ahead_3_weeks.fiscal_year` (*"Dit boekjaar, vanaf 3 weken voor het einde het
volgende"*). Tot drie weken voor het einde van het boekjaar is dat het lopende
boekjaar, daarna het volgende. Een blok over "het kamp van dit jaar" maakt zo al
voor de jaarwisseling plaats voor het nieuwe seizoen, in plaats van tot de laatste
dag de afgelopen zomer te tonen. Eerste gebruiker: `civicrm_participant` /
`blk_event_deel` (blok "Aanmelding <jaar>" op /account).

## Eigen periode: dit boekjaar tot het laatste event voorbij is (08-12-2026)

`until_eventend.fiscal_year` (*"Dit boekjaar tot het laatste event voorbij is,
daarna het volgende"*). Het lopende boekjaar, totdat het laatste event dat in dat
boekjaar begint is afgelopen; vanaf dan het volgende boekjaar. Een lijst met "de
kampen van dit seizoen" houdt zo het hele seizoen vast zolang het loopt - ook de
week die al voorbij is - en schuift de dag na het laatste kamp door, in plaats van
op 1 november of na een vast aantal weken. Zijn er in het lopende boekjaar (nog)
geen events, dan blijft het het lopende boekjaar.

Welke events meetellen, stel je per filter in (*Event types that end the season*,
optie `eventend_types`). Zonder keuze telt elk actief event mee; kies voor een
kamplijst dus de kamptypes, anders schuift de periode pas na het laatste losse
event door. De omslag volgt de cachecontext `civicrm_date` (per dag).

## License

GPL-2.0-or-later, see [LICENSE.txt](LICENSE.txt).

---

<sub>Powered by <a href="https://termius.com/"><img src="https://www.onvergetelijk.nl/sites/default/files/ozkimages/logospartners/termius.png" alt="Termius" height="14" align="absmiddle"></a>, the SSH client for teams we use to manage our servers. <a href="https://www.onvergetelijk.nl/overons/sponsoren">Our sponsors</a></sub>

## Eigen periode: sinds het einde van het laatste event (08-12-2026)

`fromlast_eventend.fiscal_year` (*"Sinds het einde van het laatste event"*). Begint op
het moment dat het laatste afgelopen event van de ingestelde types eindigde en loopt
open door. Voor werving is dat "het nieuwe seizoen": belangstelling na het laatste
zomerkamp telt voor volgende zomer, ook als die binnenkwam vóór de boekjaarwissel op
1 november (Richard, 08-12-2026; aanleiding: een formulier van 24-08). Met "=" houdt
een filter alles sinds dat moment, met "!=" alles daarvoor. De eventtypes stel je in
met dezelfde optie als bij `until_eventend` (*Event types that end the season*). Is
er nog geen afgelopen event van die types, dan valt de periode terug op dit boekjaar.
