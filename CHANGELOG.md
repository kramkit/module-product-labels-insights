# Changelog

## 1.0.0-rc.8 · 2026-12-28

- Align Composer and local archive installation instructions with the matching Product Labels and Product Labels Insights 1.0.0-rc.8 prereleases. Magento behavior and the schema are unchanged.

## 1.0.0-rc.7

- Require Product Labels 1.0.0-rc.7 or a compatible 1.x release. Install and upgrade the two modules together.
- Check the current visible area at the end of the impression interval. Scrolling a fully visible badge no longer loses the observation. Clipped and covered badges still need to meet all visibility and consent checks.

## 1.0.0-rc.6

- Pair this build with Product Labels 1.0.0-rc.6. The core gallery optimization leaves the consent and measurement path in place. The companion has no schema or measurement changes.

## 1.0.0-rc.5

- Add a store-scoped Label Insights dashboard and guided product-page holdout setup. Compare observed activity with completed study groups and review sample requirements, visibility and uncertainty.
- Keep the existing schedule and consent contract. Use Product Labels 1.0.0-rc.5, refresh Admin permissions and redeploy static content.

## 1.0.0-rc.4

- Pair with Product Labels 1.0.0-rc.4. Measurement still uses the private renderer. There are no changes to consent, attribution or the measurement schema.

## 1.0.0-rc.3

- Pair with Product Labels 1.0.0-rc.3 for the catalog verification and cache refresh changes. No measurement or consent behavior changed.

## 1.0.0-rc.2

- Pair with Product Labels 1.0.0-rc.2. Measurement continues to use the committed publication while a replacement is being verified. Consent and retention settings are unchanged.

## 1.0.0-rc.1

- Added store-bound schedules with independent study windows, allocations and reports.
- Added Admin validation and excluded simultaneous studies on the same product.
- Limited study enrollment to pages opened during the scheduled window and verified tickets against the current definition.
- Preserved the beta single-study configuration and existing report data at store-view scope.

## 0.1.0-beta.1

- Added an optional, consent-gated local measurement module for Product Labels.
- Added deduplicated family and surface reporting for visible labels, product opens and confirmed native add-to-cart outcomes.
- Added predefined 50/50 product-page holdouts with sample, allocation, visibility and retention checks for reporting.
