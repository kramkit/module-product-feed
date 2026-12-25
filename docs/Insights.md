# Feed insights

Open **Catalog > Product Feeds** and review **Feed insights**. The overview compares the last seven complete UTC click days with the preceding seven. Open a profile from the overview to review its settings and publication history. Merchants need the permissions to manage and publish feeds to view attribution insights in Admin.

The report uses deduplicated consented clicks and retained Magento orders attributed to those clicks. For example, with a UTC date of December 25, the recent week is December 18–24 and the previous week is December 11–17. The current UTC day is excluded. Checkouts can arrive up to 30 days after a click, so the younger cohort has had less opportunity to convert. Cancellations and refunds can revise either week. Use the signals to investigate before making campaign changes.

| Signal | Evidence required |
| --- | --- |
| Recorded clicks fell | At least 30 clicks in the previous week, with a loss of at least 10 clicks and 40%. |
| Attributed orders fell | At least five retained orders in the previous week, with a loss of at least three orders and 50%. |
| Orders per 100 recorded clicks fell | At least 30 clicks in each week and five retained orders in the previous week. The rate falls by at least two orders per 100 clicks and 40%. |
| Traffic without retained orders | At least 50 recent clicks and zero recent retained orders. This finding takes precedence over the order and conversion decline findings. |
| Gross merchandise margin fell | At least five retained orders per week, positive merchandise revenue, complete recorded costs and a shared base currency in both weeks. The margin falls by at least 10 percentage points. |
| ROAS fell | At least five retained orders per week, one shared sales and spend currency, positive measured spend in both weeks and positive previous ROAS. The ratio falls by at least 30%. |

A profile can have evidence for one rule and need more data for another. Zero recorded activity, a small sample, inactive collection and a report read failure have separate statuses. An empty set of findings means that the rules with enough evidence did not find a decline. Click counts can change when links, traffic or consent coverage change. Test a current destination link and verify capture before attributing a drop to campaign performance. See [Feed sales attribution](Attribution.md) for measurement details.

## JSON report

```sh
bin/magento kramkit:feed:insights
bin/magento kramkit:feed:insights 12
```

Each profile includes the store view, observed totals, coverage codes, and findings with suggested actions. Orders per 100 recorded clicks is the ratio of retained attributed orders to deduplicated clicks. It can exceed 100 when a click receives credit for multiple orders. Merchandise totals in different base currencies are listed separately. Missing values are represented by `null`. The command returns a nonzero exit code on an invalid request or a report read failure. In an all-profile run it returns the available results alongside any failed profiles.

To compare ROAS for one paid feed profile, provide verified spend for the same profile, store view and both displayed UTC periods. Supply the recent week's end date from the report so stale totals cannot be reused after the windows roll forward. For the example periods above, run the following command on December 25 UTC.

```sh
bin/magento kramkit:feed:insights 12 --recent-spend=245.90 --previous-spend=232.10 --currency=USD --spend-through=2026-12-24
```

Use measured spend in the base currency of the retained sales in both periods. An entered zero records zero spend and leaves ROAS undefined. Admin and scheduled reports use the local attribution ledger and do not fetch campaign spend.

## Admin inbox alerts

To send optional alerts to the Magento Admin inbox, add `'insights_admin_alerts' => true` inside the deployment's `kramkit_feed_attribution` settings. Leave **Send Admin inbox alerts** enabled on the feed profiles that should participate. Magento cron checks once a day. It combines new findings for a profile into one message and repeats an unresolved finding at most once every seven complete UTC click days per profile and store view. Reports with unavailable or insufficient evidence generate no inbox alerts. The job uses the Magento inbox and makes no external requests.
