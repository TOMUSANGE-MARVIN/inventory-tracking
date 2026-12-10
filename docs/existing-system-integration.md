# Link to the existing system

How the item tracking module works with the client's existing inventory system, and what is still assumed.

Their API is specified in [client-system/Endpoint_to_Source_Traceability.xlsx](client-system/Endpoint_to_Source_Traceability.xlsx). The tables it reads and writes are in [client-system/Logical_ERD_Overview.png](client-system/Logical_ERD_Overview.png).

## How it works

```
existing system API ──(GET: documents every 5 min, the rest hourly, all nightly)──► ReferenceSync ──► module tables (external_id = their id)
module scans ──► Postings ──► outbound_transactions ──(POST, every minute)──► OutboundSender ──► existing system API
```

- **Bookings.** The scan station reads the branch's open service lines from `/v1/service-transactions?branch_id=…` when it opens, every minute while open, and on Refresh (at most every 30 seconds). Lines no longer listed are closed. If their system can't be reached, the last copy is used and the station says so.
- **Supplier submissions.** After each sync, accepted submissions are checked with `GET /v1/supplier-submissions/{ref}`. Once their system has matched or created the supplier, its id becomes a supplier here, and the purchases waiting on it get that supplier.
- **Reading.** `ReferenceSync` copies branches, roles, users, products (with packs and manufacturer barcodes), services (with grams), suppliers, purchase orders, requisitions, transfers and stock levels. Records are matched by their id, so re-running only updates what changed. A record that refers to something not copied yet is skipped and reported, and the rest still go through.
- **Writing.** Each tracking action queues one posting in the same database transaction as the action itself:

  | Action | Endpoint |
  |---|---|
  | Goods received against a purchase order | `/v1/goods-receipts` |
  | Dispatch | `/v1/transfer-dispatches` |
  | Receipt | `/v1/transfer-receipts` |
  | Cancelled dispatch | `/v1/transfer-dispatches/{ref}/cancellation` |
  | Finished item | `/v1/item-disposals` |
  | Refill | `/v1/refills` |
  | Missing item written off, or found at a location | `/v1/missing-item-confirmations` |
  | Item used on a booked service | `/v1/service-usage-events` |
  | Usage reversed (service cancelled) | `/v1/service-usage-events/{ref}/reversal` |
  | New supplier met on an emergency purchase | `/v1/supplier-submissions` |
  | Emergency purchase, bought and in stock | `/v1/emergency-purchases` |
  | Approved stock take | `/v1/stock-adjustments` |

  `OutboundSender` sends postings oldest first, each with its own `Idempotency-Key`.
- **Postings held back.** Their Statuses workbook shows three places where their system still moves stock itself: approving a requisition issues Head Office stock, completing a service deducts its grams, and approving an inventory expense request adds branch stock. Each has a switch in `existing_system.post` (`EXISTING_SYSTEM_POST_HEAD_OFFICE_DISPATCHES`, `…_SERVICE_USAGE`, `…_EMERGENCY_PURCHASES`), on by default. Turned off, the module still records and tracks everything, but stores the posting as *not sent* instead of sending it. Whatever follows a held posting is held too: a dispatch's receipt, cancellation and missing-item decisions, or a usage event's reversal. Turning a switch back on doesn't send what was held, because their system already moved that stock.
- **Requisitions on dispatch.** The dispatch screen offers their requisitions and transfer orders from the last `recent_days` that are in a dispatchable status (`existing_system.dispatchable`: `APPROVED_FOR_DISPATCH`, `PARTIALLY_ISSUED`, `ISSUED`; transfers `DISPATCH_PENDING`, `DISPATCHED`) and aren't already on a dispatch that wasn't cancelled. Choosing one fills in the destination and shows what it asks for against what's scanned. The dispatch posting then carries its number and line ids.
- **Ordering.** A posting that depends on another, such as a receipt on its dispatch, waits until that one is accepted.
- **Outcomes.**
  - **Accepted:** their system applied the posting.
  - **Rejected:** a 4xx answer, meaning their rules refused it. It needs a person: fix the cause, then press Retry, which sends it with a new key.
  - **Failed:** no answer after `max_attempts` tries. The tries back off: 1, 2, 4 … minutes, up to 1 hour.
- **Tracing calls.** Every call is logged in `integration_logs` with a correlation id, which their developer can use to trace it.
- **Partly delivered orders.** Their purchase orders are only `ORDERED` or `RECEIVED`, and become `RECEIVED` after the first delivery. An order Head Office has started receiving in the module stays *partly received* here while packs are outstanding, so the rest can still be received.
- **Head Office** has no branch id in their system. Locally it is the warehouse with `external_id = 'HO'`.

## Running it

| | |
|---|---|
| Driver | `EXISTING_SYSTEM_DRIVER=fake` serves [database/fixtures/existing-system.json](../database/fixtures/existing-system.json): sample data shaped like their API. `http` calls the real API. |
| Automatic runs | `EXISTING_SYSTEM_ENABLED=true` schedules three reads: purchase orders, requisitions, transfers and stock levels every 5 minutes, with documents only from the last `EXISTING_SYSTEM_RECENT_DAYS` (60); everything else hourly; and everything in full nightly at `EXISTING_SYSTEM_FULL_SYNC_AT` (02:30). Postings are sent every minute. Only one read runs at a time. The server needs `php artisan schedule:work`, or cron running `schedule:run`. |
| By hand | `php artisan existing-system:sync [products services …]` (or `--frequent`, `--reference`, `--recent`), `php artisan existing-system:send` |
| Screen | Settings → Existing system link (`/admin/integration`, super admin only) |
| Settings | [config/existing_system.php](../config/existing_system.php) |

## Module-only features

None of these is sent to the existing system.

- **Client requests** (`/admin/tracking/client-requests`) cover items a client asks for that the salon doesn't stock, such as earrings. A branch takes the request with the client's name, phone, the item, the price quoted and any deposit. It then marks the item ordered (optional), in (what the salon paid for it) and collected (what the client paid in total, and the till receipt number), or cancelled with a reason. The item never enters stock. The *Client requests* report shows, for each request, what the client paid against what the salon paid.
- **Low-stock alerts.** An alert is raised when a product's level at a location falls to its minimum (see assumption 24), and clears once the level is back above it.
  - Every stock change in the module checks straight away. So does every sync of their stock levels, and `stock-alerts:check` runs every 5 minutes.
  - A new alert emails that location once. A daily summary (`stock-alerts:summary`, at `LOW_STOCK_SUMMARY_AT`, default 07:00) lists everything still low.
  - Who gets the emails:
    - the addresses in `LOW_STOCK_EMAILS`, and active super admins: every location
    - the location's own email address, and that branch's active admins: their branch only
  - Synced users have placeholder addresses, so they get no email until a real address is entered on the Team screen.
  - Emails go through the queue, so production needs a queue worker (`php artisan queue:work`).
  - Alerts also appear on the dashboard, in the notification bell and in the *Low stock* report.
- **Activity log** (Reports → Activity log). Every scan, transfer, goods receipt, missing-item decision, service-usage reversal, emergency purchase, new supplier, stock take, client request, low-stock alert, correction, team change and sign-in is written once with who, where, when, and (for status changes) the values before and after. The log can't be changed or deleted. Branch admins see their branches and their own actions.
- **Reports.** Each report has date and location filters and downloads to Excel or PDF: losses, transfers, usage, branch comparison, stock value, movements, corrections, emergency purchases, client requests, low stock, stock takes, refills and the activity log.

Settings for these are in [config/tracking.php](../config/tracking.php).

## Assumptions to confirm with their developer

1. **Authentication.** We assume OAuth 2 client credentials with the scopes listed in the config. A fixed token (`EXISTING_SYSTEM_TOKEN`) also works.
2. **Response shape.** We assume:
   - lists are `{"data": [...], "meta": {"next_cursor": ...}}`
   - errors are `{"error": {"code", "message"}}`
   - an accepted posting returns its reference in `data.transaction_reference`
3. **Branch records.** Each has `branch_id`, `name`, `location_type` (`HEAD_OFFICE`/`BRANCH`) and `status`.
4. **Requisition and transfer lines.** Each has `line_id`, `product_id`, `pack_id`, `quantity_packs`, `quantity_base` and `status`. The workbook only names their columns.
5. **Request bodies of postings.** These are provisional (see [Postings.php](../app/Services/ExistingSystem/Postings.php)). The workbook gives the natural keys and rules, but not every field.
6. **Cancellation version check.** The `If-Match` version isn't sent yet. We need to know where the dispatch version comes from.
7. **Role mapping.** `existing_system.roles` is empty until we have their role list.
8. **Staff sign-in.** Their API shares no usernames, emails or passwords. Synced users get a placeholder email and can't sign in until this is settled.
9. **Base quantities in postings.** Lines carry `pack_id`, `quantity_packs` and `quantity_base`. For labelled items, `quantity_base` is what is left in them. QUANTITY-tracked lines have no barcodes. Item disposals send:
   - `initial_quantity_base`: what this fill held
   - `configured_deductions_base`: what services took
   - `repacked_out_base`: what was poured into other containers, which their refill posting already moved
   - `residual_quantity_base`: what is left, negative when more was used than the fill held
   - `reason`: given when a lot was left

   The rule is residual = initial − configured deductions − repacked out. The workbook names the rule but not these field names.
10. **Goods receipt request body.** Each line carries `line_id` (the purchase order line), `pack_id`, `delivered_packs`, `accepted_packs`, `rejected_packs`, `rejection_reason`, `accepted_base_quantity`, `unit_cost_per_pack`, `over_delivery_approved` and its approver, `barcodes_generated`, `single_use_quantity` and the item barcodes. The workbook gives the rules but not these names. We assume their system replies to an over-delivery that wasn't approved with a 4xx error.
11. **Receiving without a purchase order.** *Receive new stock* (opening stock, direct deliveries) adds stock in the module only and posts nothing. Their workbook mentions an "approved direct receipt" but doesn't say how it is posted.
12. **Missing-item confirmation body.** One posting per case: a labelled unit, or the packs a counted line came up short. It carries `module_missing_id`, `module_dispatch_id`, `product_id`, `pack_id`, `item_barcode` (null for counted packs), `empty_container`, `quantity_packs`, `quantity_base`, `outcome` (`WRITE_OFF` or `FOUND_AT_LOCATION`), `found_location`, `reason`, `approver_user_id` and `decided_at`. It waits until the transfer receipt that reported the item missing is accepted. Their workbook gives the outcomes and the approval rule but not these names. We send `module_dispatch_id` rather than their dispatch reference, and only super admins can decide, until their approval roles are mapped (see 7).
13. **Service transaction records.** Each has `service_line_id` (or `id`), `booking_number`, `branch_id`, `business_date`, `service_id`, `staff_employee_id`, `status` and `client_reference`. Users may carry an `employee_id`, so a worker's own bookings are listed first; without it the station shows "Staff #id".
14. **Service usage event body.** It carries `module_usage_id`, `service_line_id`, `booking_number`, `branch_id`, `item_barcode`, `product_id`, `pack_id`, `service_quantity_base` (configured for the service), `quantity_base` (this item's share), `allocation_group_size`, `staff_employee_id`, `actor_user_id` and `used_at`. A reversal carries `reason`, `approver_user_id` and `reversed_at`, and goes to the event's `transaction_reference`.
15. **GAP-25, splitting the amount.** We follow their recommendation. A service's configured amount is deducted once per service line. When k items of the same product are used on one line, each gets 1/k, and items still in use are rebalanced as more are scanned. Events already queued keep the share they were sent with. Until they confirm, `quantity_base` per event is our figure; their system decides what it deducts.
16. **Checks made before posting.** The module refuses these locally, with the same rules as their API:
    - a product not configured for the service
    - an item scanned twice for one line
    - an item at another branch
    - a line no longer open

    Approved substitutes aren't supported yet, because the workbook doesn't say how they are marked. Reversals need a branch admin and a reason. An item that is already finished can't be reversed.
17. **Without a booking.** If a branch has no open lines (Head Office, or their system has none), the station still counts clients on items as before, and nothing is posted.
18. **Refill request body.** It carries:
    - `refill_no` and `refill_type`: `REPACK` (from a bulk item) or `PURCHASED` (a bought refill)
    - `quantity_base`: a container can be filled less than full
    - `pack_id`, `location` and `note`
    - for a repack, `source_product_id`, `source_pack_id` and `source_item_barcode`

    The workbook says "repack from bulk product or purchased refill" and "source product given for REPACK", but gives no field names. We assume their system takes the bulk amount off the source product. A bought refill carries no cost or supplier yet.
19. **Residual tolerance.** Their system holds a disposal for review when the residual is above its tolerance, which the workbook doesn't give. Locally, finishing an item with more than `EXISTING_SYSTEM_RESIDUAL_TOLERANCE` percent (default 15) left asks the person to confirm and give a reason. This applies only when services or repacks were recorded on that fill. We read `PENDING_REVIEW` from `data.status` in their answer and show it in the Usage report.
20. **Emergency purchases.** The flow in the module:
    - **Request:** a branch (not Head Office) asks for the purchase.
    - **Approval:** a branch admin of that branch, or a super admin, approves it with an `approved_maximum`. Nobody approves their own request.
    - **Purchase:** someone other than the approver records it, with the amount paid, the supplier, and a receipt photo or `missing_receipt` with a reason. If the amount paid is over the maximum, an approver other than the purchaser accepts it first.
    - **Posting:** the stock goes in at the branch, labelled or counted, and the purchase is posted.

    The body carries the branch, product, pack, packs, base quantity, `actual_amount`, `approved_maximum`, `over_limit_approved_by`, `supplier_id` or `supplier_submission_ref`, `receipt_image_url`, `missing_receipt` and its reason, the requester, approver and purchaser, the times and the barcodes. The receipt image reference we send is a signed link to the photo in the module. Their workbook says only "receipt image reference", so they need to say whether they want the file uploaded instead. The variance against `reference_price` is shown in the module and not posted. Until roles are mapped (7), "approval role" means our admin and branch-admin roles. Their role permission `PURCHASE.EMERGENCY.APPROVE` isn't used yet.
21. **Supplier submissions.**
    - **Body:** `module_supplier_ref`, `name` (100 characters at most), `phone` (E.164; Ugandan `07…` numbers are converted), `tin`, `branch_id` and `is_emergency_supplier`.
    - **Duplicates:** we refuse locally a name, phone or TIN that matches a supplier we already have, and reuse an open submission with the same name.
    - **Their answer:** we assume `GET /v1/supplier-submissions/{transaction_reference}` returns `status` (`MATCHED`, `CREATED`, `PENDING_REVIEW` or `REJECTED`) and `supplier_id`.
    - **Purchases with a new supplier:** these wait until the submission is accepted, and refer to it by `supplier_submission_ref`.
22. **Stock takes.**
    - **Counting:** a branch admin, or a super admin, counts a location. They scan every labelled unit and enter or scan the packs of counted products. The official levels are re-read from `/v1/stock-levels` when the count starts.
    - **Each line:** the official level and its `version`, what was counted (labelled units at what the module says is left in them), and the difference. Any difference needs a reason.
    - **Approval:** Head Office approves, and never the person who counted.
    - **On approval:**
      - labelled units recorded there but not found are written off
      - units found there but recorded elsewhere are moved there, and a missing unit that turns up closes its missing case as found
      - every product's module stock there is set to the count
    - **Posting body:** `module_stocktake_id`, `location`, `counted_by`, `approver_user_id`, `counted_at`, `approved_at`, and per line `product_id`, `expected_base`, `expected_version`, `counted_base`, `delta_base` and `reason`. A product they have no level for is posted with `expected_base` 0.
    - **Their stock changed since the count:** they answer 409 `CONFLICT_VERSION`. The module shows "count again", but it doesn't undo the module's own changes, because those match what was physically counted.
    - **Field names:** the workbook gives the rules, not these names.
23. **Updates only.** `updated_since` isn't used yet. Every sync reads everything, which is fine at the current data size.
24. **Minimum levels.** Low-stock alerts use `minimum_level` from their stock levels. Their mapping says it is branch-specific when there is one, otherwise the re-order level. A `null` or zero means no alert. If they report no level for a product at a location, the module falls back to the product's `reorder_level`. Between reads the module follows the level itself: their quantity, plus whatever the module has moved since that read. This works only if their quantity already includes our accepted postings when we read it.
25. **Client-requested purchases have no endpoint.** These are items a client asked for that the salon doesn't stock. The client pays, so the item is neither stock nor a business cost, as their reply on accounts put it. Nothing is posted. The client's payment goes through their till as a normal sale, and the module keeps only the receipt number. If they want these in their system, we need an endpoint.
26. **Their audit log.** Their proposed `int_audit_log` records API actions on their side. The module keeps its own activity log of what staff do in the module, and the two aren't linked. Each posting's correlation id in `integration_logs` is the way to match them up.

## Not built yet

- Undoing a goods receipt. Their API has no reversal endpoint for receipts, so a wrong receipt has to be corrected in their system.
