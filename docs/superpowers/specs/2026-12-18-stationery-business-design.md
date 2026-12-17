# Stationery business type

Status: for the owner's approval. Sources: "Prompt to the AI Stationary.docx" and "BIASHARA-KIDIGIT_Stationery_Requirements.docx" (v0.1, 17 Dec 2026). The owner answered the review questions on 18 Dec 2026.

## Why

Stationery shops sell products (pens, books, paper) **and** services (photocopy, printing, binding, lamination, passport photos, typing, internet). A service uses up stock: a bound document takes a spiral, a transparency and a manilla. The owner needs sales, stock and profit to include both.

## Decisions (owner, 18 Dec 2026)

| # | Decision |
|---|---|
| 1 | A new business type **Stationery**, built on the retail engine (the one Hair & Beauty uses) plus the stationery features. |
| 2 | Build **Phase 1** first, then Phases 2 and 3. |
| 3 | A central store with shops and distribution, as retail. A business may also be **single-shop**: when ticked, it has exactly one shop and purchases go **straight into that shop** (no store, no distribution). |
| 4 | Products sell in a **base unit and a pack unit** (one pen, or a box of 50). Stock is kept in the base unit. |
| 5 | Cost by **weighted average**, for stationery only. Retail keeps its current cost method. |
| 6 | Toner and ink are recorded as **expenses**, not tracked as stock, in Phase 1. |
| 7 | Duplex: charge **per printed side**; use paper **per physical sheet**. |
| 8 | One fixed price per service variant in Phase 1. Bulk and customer-specific prices come in Phase 2. |
| 9 | Wholesale prices for products use the existing optional **Wholesale & Retail** setting. |
| 10 | No credit (pay-later) sales in Phase 1. Debt and part payments come with customer orders in Phase 2. |
| 11 | Plans: start with copies of the three retail plans (Starter, Business, Professional), adjustable on the Plans page. |
| 12 | Roles: the existing roles and permissions system. |

**Defaults taken where the documents disagree** (the owner can change them):

- **Binding:** both spirals and plastic combs are set up as products, each with its sizes.
- **Photocopy paper:** an A4 copy uses A4 paper. The prompt's "A3" is treated as a typo.
- **Expiry tracking:** off for stationery. The prompt's cosmetics wording was copied from the hair template.

**Not changed:** Hair & Beauty, Wholesale & Retail and Vehicle businesses behave exactly as today.

## Phase 1 (to build now)

### 1. The business type

- `Business::TYPES` gains `stationery`. A super admin creates it in the **New business** wizard: **Stationery** next to Retail, Wholesale & Retail and Vehicle.
- **Single shop (buy directly into the shop):** a box in the wizard. When ticked, the business gets one shop, the distribution module is off, and the shop cannot be joined by a second one. When not ticked, it gets a store and shops as retail.
- **Retail family.** Every retail screen and API (products, categories, stock, purchases, distributions, sales, clients, expenses, reconciliations, bank, reports, attendance, SMS, AI reports) accepts **retail and stationery**. Vehicle screens stay vehicle only. Permissions tagged for retail also apply to stationery.
- **Plans:** three stationery plans seeded as copies of the retail ones (same limits and prices), each of type `stationery`. A stationery business can only be on a stationery plan.

### 2. Products: base unit and pack unit

- **Base unit:** the existing product `unit` (sheet, piece). Stock is always in base units.
- **Pack (optional):** a pack name, the number of base units in a pack, and a pack selling price. Examples: *ream = 500 sheets*, *box = 50 pens*.
- **Purchases:** a quantity entered **in packs or base units**. Packs are converted to base units for stock. The cost per base unit is the line cost ÷ base units.
- **Sales:** each product line chooses **base unit or pack**. The pack price applies to packs. Stock goes down by the base units sold.
- **Product fields** from the requirements, kept where the system already has them: category, name, SKU or barcode, unit, prices, wholesale threshold, low-stock level. Added: brand, specification (e.g. 80 GSM), size, usage (sale, service or both).

### 3. Services

- **Service:** a name, an activity (Printing, Photocopy, Scanning, Binding, Lamination, Passport, Typing, Internet, Online applications, Design, Stamps, Other), a charging unit (page, document, piece, set, minute, hour, application), a price and active or not. Examples: *Print A4 colour – page – 500*, *Binding 12 mm – document – 1,500*.
- **Activities on/off:** switching an activity off hides its services from sales. The owner sets prices.
- **Material recipe:** each service lists the products it uses per charged unit, e.g. *Binding 12 mm → 1 spiral 12 mm + 1 transparency A4 + 1 manilla A4*, or *Lamination A4 → 1 A4 pouch*. A paper line can be marked **per sheet**, so duplex printing uses one sheet for two sides. Scanning and typing have no recipe.

### 4. Selling services and products together

- The **New sale** screen takes **products and services in one sale**, with the same payment methods, discounts and receipt as today.
- **Service line:** a quantity of charged units (pages, documents and so on). For per-sheet paper there is a **duplex** tick: sheets = sides ÷ 2, rounded up.
- **At sale:** the recipe's materials are taken from the shop's stock (stock movement `service_use`, linked to the sale). Each sale deducts materials once.
- **Revert:** reverting a sale returns the products and the service materials it took.

### 5. Weighted-average cost (stationery only)

- Each product keeps an **average cost per base unit**. A purchase updates it: (stock × average + quantity × cost) ÷ (stock + quantity).
- A product sale records its cost at the average. A service line's **material cost** is the sum of its materials at their averages.
- **Profit:** product profit is price − average cost. Service profit is price − material cost.

### 6. Dashboard and reports

- **Dashboard:** total sales split into **products** and **services**, services broken down **by activity**, gross profit, expenses, net profit, low-stock items, stock value. Daily and monthly views, by shop or all shops.
- **P&L and sales reports** include service revenue and material cost. A **material use** report shows what each service used, by product and period.
- Existing reports, the weekly and monthly email reports, the sales summary SMS and the purchase forecast keep working and include services where they report sales.

### 7. Permissions

Existing keys apply as in retail. New keys:

- **Manage services and their prices** (`services.manage`, admin base): add and edit services, prices and recipes, and switch activities on or off.
- **See costs and profit** stays with the existing report and price permissions. A seller sells services but does not see their costs.

## Phase 2 (outline, after Phase 1 is accepted)

- **Machine counter reconciliation:** daily or per-shift opening and closing readings per machine. Actual pages are compared with recorded paid pages and approved wastage. Unaccounted pages and their value go to the owner for review (a variance is not proof of theft).
- **Wastage:** printing errors, jams, damaged spirals or pouches, tests and internal use. Each records the employee, material, quantity, cost and reason. It needs approval (new permission **Approve wastage**) and is deducted once.
- **Customer orders and jobs:** order → quotation → optional deposit → assign → process → complete → collect balance → deliver with receipt. Part payments, credit customers, collection deadlines and customer debt.
- **Equipment register:** asset ID, purchase date and cost, serial number, location, warranty, maintenance history, depreciation and status. Counter readings link to it.
- **Pricing:** bulk discounts and customer-specific prices.

## Phase 3 (outline)

SMS for orders ready and debt reminders. Material purchase forecasting, extending the existing forecast. Employee performance. Attendance already exists and is shared.

## Tests (Phase 1)

- The type and the wizard: single shop and store-and-shops; a stationery plan only; retail routes accept stationery and vehicle routes refuse it; Hair & Beauty and vehicle suites unchanged.
- Packs: purchase in packs converts to base units and cost; a sale in packs uses the pack price and reduces base units.
- Services: a recipe deducts materials at sale; duplex sheets; revert returns materials; a deactivated activity cannot be sold.
- Weighted average after several purchases; product and service profit; the dashboard split by products, services and activities.
- Permissions: `services.manage`; a seller sells but does not see costs.

## Left to the builder

Screen layouts, labels and the order of menu items, following the existing retail screens.
