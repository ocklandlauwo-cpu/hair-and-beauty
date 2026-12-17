# Vehicle SRS: decisions requiring approval

The owner approved all ten recommendations on 17 Dec 2026 ("approve all").

| # | Decision | Approved | Status |
|---|---|---|---|
| 1 | Payment allocation | Oldest unpaid instalment first, then the current one. Pending and rejected payments don't count. | Already built. |
| 2 | Trial limits | 30-day trial. Until the first payment (trial, grace, extensions), limits are capped at the smallest active plan of the business type. | Built (f9ebb14 and the follow-up fix). |
| 3 | Grace period | 7 days after the subscription ends, with full use and a warning. | Already built. |
| 4 | Annual discount | The same rule for both business types: annual = 10 × monthly ("2 months free"). | Data: the super admin sets each plan's annual price on the Plans page. Not changed by the developer. |
| 5 | Extra SMS pricing | One fixed price per SMS pack, the same for every business. | **Needs the price from the owner**, then the add-on form fills it in. |
| 6 | Driver per vehicle | One primary driver per vehicle and one vehicle per driver. Shifts would be a separate project, only on demand. | Already built. |
| 7 | After expiry | Read-only after the grace period: view and export only, until renewal. | Already built. |
| 8 | Security deposit | A deposit settlement step when an agreement ends: refund, deduct (with a reason) or forfeit, recorded and audited. | Built (5c2843e). |
| 9 | Settlement | Drivers pay the business directly. The platform records and approves, and holds no money. | Already built. |
| 10 | Package limits | Separate plan sets for retail and vehicle businesses; a business that needs both holds two accounts. | Already built. |
