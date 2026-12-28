# KramKit Product Labels Insights

Product Labels Insights is an optional Magento Open Source companion for KramKit Product Labels. It records consented family-level impressions, product opens and confirmed add-to-cart outcomes by storefront surface. Each store view can schedule its own 50/50 product-page holdouts. Reports are generated from the store's Magento database.

## Install the release candidate

Install this prerelease on a disposable Magento store for compatibility and merchant acceptance.

```sh
composer require kramkit/module-product-labels:1.0.0-rc.7 kramkit/module-product-labels-insights:1.0.0-rc.7
```

## Install and enable

Install Product Labels `1.0.0` first. Insights `1.0.0` requires a stable core in the 1.x series. For an upgrade from a prerelease, update both Composer path repositories to the new version and require both packages in the same transaction. Extract this companion archive into `packages/product-labels-insights` under the Magento root and register the local Composer path as shown below.

```sh
composer config --json repositories.kramkit-labels-insights '{"type":"path","url":"packages/product-labels-insights","options":{"symlink":false,"versions":{"kramkit/module-product-labels-insights":"1.0.0"}}}'
composer require kramkit/module-product-labels:1.0.0-rc.7 kramkit/module-product-labels-insights:1.0.0-rc.7
bin/magento module:enable KramKit_ProductLabelsInsights
bin/magento setup:upgrade
```

Run your normal Magento compilation, static content deployment and cache refresh. Start Magento cron so expired measurements are removed. In **Stores → Configuration → Catalog → Product Labels → Label Insights**, turn on **Enable Consented Measurement** for the intended store view. Product Labels must also be enabled there. Refresh the Magento and external full-page caches after changing these settings. Measurement is off at installation.

## Consent integration

In a first-party theme or consent adapter, provide a synchronous function that returns Boolean `true` exclusively when the merchant's consent platform has confirmed permission for product label measurement. The method below named `getConsent` is the site's own consent implementation.

```js
window.kramkitProductLabelsInsightsConsent = () => getConsent('product_label_measurement') === true;

function productLabelConsentChanged() {
    document.dispatchEvent(new Event('kramkit-labels:consent-change'));
}
```

Call `productLabelConsentChanged()` when consent becomes known, changes or is withdrawn, including changes reported from another tab. Make the function available before the first product label batch on a page when consent is already known. Keep the function current when the page is restored from the browser's back-forward cache. Unknown, denied or failed consent checks leave measurement inactive. Activation later in a page allows observational measurement, while holdout enrollment requires confirmed consent before the page's first label batch. The static storefront script can be served while permission is pending. It starts no analytics requests, sets no visit identifier and reads no Insights storage until permission is confirmed.

Withdrawal clears active measurement and the visit value for that tab, removes pending events and refreshes the storefront labels. Events already received by Magento remain in the aggregate reporting period. Disable **Enable Consented Measurement** and refresh full-page caches to stop the feature at store level.

## Measures and limits

| Measure | Counting rule |
| --- | --- |
| Impression | At least half of an actual badge is visible on a foreground page for approximately 350 ms. The browser checks layout visibility, viewport intersection and whether foreground elements cover the badge. |
| Product open | A shopper activates a recognized product title or photo link for the same card after its visible badge. This measures the interaction with that link. |
| Cart addition | Magento emits its successful native cart addition event for the same product after a tracked exposure or study opportunity on that page. Quote requests never store the placement ticket in their buy request. |
| Holdout opportunity | The same product-page title reaches the visibility threshold for either arm. Treatment badge visibility is checked separately. |

Observational counts are deduplicated by consenting visit, UTC day, store view, family and surface. Every outcome is counted at most once in that group. Outcomes must occur within ten minutes of exposure on the same page, and cart counts require a supported Magento native same-origin form. Custom add-to-cart widgets, API carts, post-navigation attribution, completed orders and refund data are outside this measurement. Cart, mini-cart and checkout label surfaces are excluded. Confirm form and product link coverage with your storefront theme before relying on counts.

The feature uses a random tab session value with a four-hour lifetime in `sessionStorage`, and a store-, family- and purpose-scoped digest for deduplication. Magento stores flags and reporting dimensions without the raw tab value, customer or quote ID, SKU, shopper IP, or page URL. Short-lived signed placement tickets bind reported actions to Magento-issued placements. Shop infrastructure should keep standard request logs and access controls under its own privacy policy and avoid logging analytics request bodies and headers. The module sends measurement to Magento on the same origin and includes no external export or third-party tracker. Scheduled cleanup keeps 45 UTC days of measurement.

## Admin dashboard and guided scheduling

Open **Marketing → Label Insights**, choose an authorized store view, and select **View insights**. The dashboard shows the last 14 UTC days of reportable local observations, the measurement setting and exclusions, and each configured holdout's status, sample counts and guardrails. Counts below the privacy threshold are suppressed. For a completed eligible study, the difference in cart rates includes an approximate 95% Newcombe interval based on Wilson limits. The independence assumption and other sources of uncertainty limit its interpretation. Observational rows are associations and cannot establish a label's effect.

Grant **View Label Insights** to read reports. The core module's store restrictions apply. Scheduling and removal also require **Manage Label Insight Studies** and the core **Publish** permission for the selected store. Enabling measurement leaves collection inactive until the consent integration explicitly grants permission.

To schedule a study, enter its unique ID, label family code, product entity IDs from the Catalog Products grid, UTC start and end, minimum eligible sample per arm and visibility threshold. Choose products assigned to the selected website. Check the family beside the product name and plan the sample before saving. Only future studies may be removed from the dashboard. Started studies are preserved to protect their definitions and results. The dashboard preserves other valid store-specific definitions, including legacy definitions, and rejects stale changes or overlapping product windows. An invalid, inherited or externally overridden schedule must be resolved in store configuration before managing it here. The existing advanced JSON setting and CLI remain available to administrators. Export results before retention expires.

## Holdout schedules

Choose an optional merchandising label positioned next to the product name. The study is restricted to the named family on product detail pages for the product entity IDs and store view you specify. Use one target family, keep its placement and relevant campaigns fixed throughout the study, and keep any required product or commercial disclosures outside the tested family. Both arms can see the product title. Treatment can see the resolved label, and control omits that label before rendering. The experiment tests the label display on the product page. Choose products and surfaces that limit exposure to the same message elsewhere.

As an alternative to the dashboard, set **Holdout Study Schedule JSON** in the target store view before the scheduled start. Enter that store view's numeric `store_id` and up to 12 study definitions with unique IDs. Separate stores have separate schedules, allocations and reports. A store can run overlapping windows for disjoint product lists. Studies sharing a product must have non-overlapping windows, even when testing different families. A newly starting window can meet the exclusive end of the previous one. An invalid, mis-scoped or ambiguous schedule leaves ordinary consented measurement and storefront labels available without holdouts.

Use exact UTC timestamps and select a prospective sample size appropriate for the minimum effect you want to detect. Each arm requires at least 100 opportunities, each window is 1 to 28 days, and each study accepts up to 100 product entity IDs. The visibility threshold applies to treatment opportunities. The fixed allocation guardrail withholds the result if the sample-ratio imbalance reaches a z-score of 3.29. Use a new study ID and future window if the definition, campaign, theme or eligibility conditions change or if the run is paused.

```json
{
  "store_id": 2,
  "studies": [
    {
      "id": "spotlight-name-placement",
      "family": "spotlight",
      "products": [125, 126, 130],
      "start": "2027-03-01T00:00:00Z",
      "end": "2027-03-15T00:00:00Z",
      "minimum_per_arm": 500,
      "minimum_visibility": 0.8
    },
    {
      "id": "care-name-placement",
      "family": "care",
      "products": [225, 226],
      "start": "2027-03-05T00:00:00Z",
      "end": "2027-03-19T00:00:00Z",
      "minimum_per_arm": 500,
      "minimum_visibility": 0.8
    }
  ]
}
```

The study definition digest isolates results after a setting changes. A consenting tab receives a stable arm for that store and definition during its visit. Pages opened before the study began remain outside it, even if they stay open past the start. Each visit can contribute one eligible opportunity and one cart addition per study, even across the configured products. Use the result for the defined consenting visits and native same-page cart outcome. The report provides a point estimate.

On upgrade, an existing beta definition saved directly at store-view scope remains readable as a single study. To add studies, wrap the unchanged definition in the `studies` array with the matching `store_id`. Preserve the ID, products, window and thresholds to keep existing results. An inherited beta definition requires an explicit store schedule. Keep completed definitions until you have exported their results. Refresh static content and full-page caches during upgrade. A cached beta script receives observational metadata only on the new backend.

## Reports

Use the Magento CLI on a host with the normal database connection and authorized shell access.

```sh
bin/magento kramkit:product-labels:insights --store=default --days=14 --format=json
bin/magento kramkit:product-labels:insights --store=default --days=14 --format=csv
bin/magento kramkit:product-labels:insights --store=default --studies
bin/magento kramkit:product-labels:insights --store=default --study=spotlight-name-placement
```

The first two commands return observational associations grouped by family and surface. These reports use UTC days including today. The third lists the selected store's study IDs, definitions and scheduled windows. The fourth returns JSON for one study and uses its own date window regardless of `--days`. With one study in a store, `--study` also selects it. The report gives the difference in cart addition rates (treatment minus control as a proportion) after the window closes and the sample target and guardrails pass. It shows the status while scheduled, running, too small, imbalanced, below the visibility guardrail or older than retention. Observational groups below five impressions and study arms with fewer than five opportunities are suppressed. Reports contain aggregate data only. Export completed results before the first study day leaves the retention window.

## Verify before enabling on a live store

- With preference unknown or declined, open the storefront with a blank tab session. Confirm native labels render without any Insights collection request, custom visit header or Insights session storage. Repeat after a prior grant is withdrawn. Check the normal label request and storefront after disabling the setting.
- With permission confirmed, render a listing badge at least half visible and activate its product link. Repeat the page render, use a hidden carousel slide, and verify a covered or offscreen badge does not qualify. Confirm a valid native add counts and a rejected or abandoned add produces no cart action.
- Schedule temporary holdouts across two staging store views. Use separate consented tab sessions to sample both arms. Confirm the same product stays ordinary before the window and in an unconfigured view. Confirm control omits the badge, treatment checks badge visibility, a visible title qualifies either arm, and consent withdrawal restores normal rendering. Verify a tab opened before the scheduled start stays outside the study. Confirm the report withholds the cart-rate difference until the window closes and the allocation, visibility and minimum sample gates pass.
- Check the store and theme on each supported cache path and native cart entry point. Verify store separation, collection rejection for cross-origin or malformed requests, and retention with Magento cron.
