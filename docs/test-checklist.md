# Item tracking module: test checklist

This checklist goes through every step of the agreed process flow (*Item Tracking – Process Flow*, November 2026), then the exceptions and the reports. For each step, do what it says and compare the result with **You should see**. Tick the box when it matches. If it doesn't, note what happened in the Notes column, with a screenshot if you can.

It runs on **sample data**: products, branches, staff and bookings shaped like the existing system's. Nothing here touches the existing system. Use a phone or a barcode scanner wherever the step says *scan*. Typing the code into the "Type or scan a code" box also works.

---

## Before you start (developer)

1. Start from an empty database, then copy in the sample data. **This erases the local database.**
   ```
   php artisan migrate:fresh --seed
   php artisan existing-system:sync
   php artisan stock-alerts:check
   ```
2. Keep these running in separate terminals:
   ```
   php artisan serve
   php artisan queue:work            # sends the emails
   php artisan schedule:work         # the 5-minute alert checks and the daily summary
   ```
   Emails aren't sent for real. They're written to `storage/logs/laravel.log`.
3. Sign in at http://127.0.0.1:8000 as the super admin, **admin@sparkle.test** / **password**.
4. Staff copied from the existing system can't sign in yet; how staff sign in is still being agreed with their developer. Open **Team & access** and give these four a test email, a password and a role:

   | Person | Role | Branch | Use |
   |---|---|---|---|
   | Grace Namubiru | Super admin | – | Head Office |
   | Sarah Nakato | Branch admin | Kansanga | Kansanga's manager |
   | Peter Okello | Branch admin | Ntinda | Ntinda's manager |
   | Joan Atim | Worker | Kansanga, station "Hair chair 1" | A stylist; her bookings come first |

   Use a different browser, or a private window, for each person, so you can switch between them without signing out.

**Sample data to know**

| | |
|---|---|
| Purchase order | **PO-2026-0101** from Beauty Supplies Ltd: 24 × Keratin Shampoo 1L, 1 × Hair Relaxer (10.8 kg pack), 10 × Disposable Nail Tips |
| Manufacturer barcodes | Keratin Shampoo **6001067004516**, Leave-in Conditioner **6009801234567**, Hair Relaxer **6001234500018** |
| Counted, not labelled | Disposable Nail Tips (packs of 100) |
| Refillable | Leave-in Conditioner 5L |
| Transfer order | **TR-2026-0012**: Head Office → Ntinda, 2 × Hair Relaxer 1.8 kg |
| Bookings | Kansanga: **BK-55012** Wash & Blow-dry (Joan), BK-55013 Relaxer Treatment. Ntinda: BK-55020 Manicure |
| Official levels | Kansanga shampoo 2.45 L against a minimum of 3 L, so it starts low |

---

## A. Moving stock

### Step 1: Stock received at Head Office (Grace)

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | **Receive purchase order** → open PO-2026-0101. Scan 6001067004516 ten times and save. | 10 shampoo bottles received; the order shows *Partly received*, with 14 still to come. | |
| ☐ | Print the labels for that receipt. | 10 labels, SP-…, one per bottle, each with a barcode that scans. | |
| ☐ | Receive the rest: 14 shampoo, the relaxer pack and 10 packs of nail tips. | The order shows *Received*. The nail tips get no labels; they're counted. | |
| ☐ | Try to receive more shampoo than was ordered. | Refused unless the over-delivery is approved. | |
| ☐ | **Receive new stock** (no purchase order): 3 × Leave-in Conditioner 5L and 2 × Hair Relaxer 1.8 kg at Head Office. | Labels for each one. | |
| ☐ | **Where is this item?** → scan one of the bottles. | Keratin Shampoo, In stock, Head Office, its batch and who received it. | |

### Step 2: The branch requests stock

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | (Comes from the existing system.) **Transfers** → **Dispatch**, From Head Office. Open the *For their requisition or transfer order* list. | TR-2026-0012 for Ntinda is offered. RQ-2026-0045 isn't, because it's only *submitted* and not yet approved. | |

### Step 3: Dispatch (Grace)

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | Choose TR-2026-0012. | *To* fills in Ntinda; the list shows *0 / 2 packs* of Hair Relaxer. | |
| ☐ | Scan the two relaxer tubs from step 1, then dispatch. | *2 / 2 packs*, then the transfer is listed as In transit. Both tubs are *In transit*. | |
| ☐ | New dispatch to **Kansanga**: 6 shampoo, 2 conditioners and 3 packs of nail tips (scan a bottle's label for each unit; for the tips, enter the packs). | Dispatched. Head Office's shampoo stock drops by 6. | |
| ☐ | Scan a bottle that is already in transit. | Refused, saying where it is. | |
| ☐ | Scan the same bottle twice on one dispatch. | A warning only; it's counted once. | |
| ☐ | Make a third dispatch by mistake (any 1 bottle, to Kololo), then cancel it with a reason. | The bottle is back in stock at Head Office. | |

### Step 4: Received at the branch

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | As **Grace**, open the Kansanga transfer. | She can't confirm it: only Kansanga can. | |
| ☐ | As **Peter** (Ntinda), look for the Kansanga transfer. | He doesn't see it. | |
| ☐ | As **Sarah**, receive the Kansanga transfer: scan 5 of the 6 shampoo bottles, both conditioners, and count 3 packs of tips. Confirm. | Received with a discrepancy; 1 bottle is marked **Missing**. | |
| ☐ | Scan a Head Office bottle that wasn't on the transfer. | Refused: it's not on this transfer. | |
| ☐ | As **Peter**, receive the relaxer transfer in full. | Received. | |
| ☐ | As **Grace**, **Missing items** → decide on the missing bottle: write it off with a reason. | Written off; it appears in the losses report. | |

---

## B. Serving customers

### Step 5: A service given to a customer (Joan, at Kansanga)

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | Sign in as Joan. | She goes straight to the **Scan station** and can't open other screens. | |
| ☐ | Choose booking BK-55012 (Wash & Blow-dry). | It's first in the list (her booking), showing shampoo 20 ml and conditioner 15 ml. | |
| ☐ | Scan a shampoo bottle and a conditioner. | Both accepted; the sealed ones become *In use*. | |
| ☐ | Scan the same bottle again on the same booking. | Told it's already scanned for this service; it's counted once. | |
| ☐ | Scan the relaxer at Kansanga, or any item not on this service. | Refused: that product isn't part of this service. | |
| ☐ | Scan an item that is at Ntinda. | Refused, saying where it is. | |
| ☐ | Mark the booking done. | It leaves the list. Her recent scans show it. | |
| ☐ | As **Sarah**, reverse one of Joan's scans with a reason (*service cancelled*). | Reversed. Joan can't reverse it herself. | |

### Step 6: Item finished

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | At the station, *Scan an item that is used up* → scan the shampoo bottle in use. | It asks for a reason, because a lot is left in it. Give one: it's **disposed** and leaves stock. | |
| ☐ | Do the same with the conditioner (refillable). | It becomes **Needs refill** and appears under **Refills**. | |

### Step 7: Refill (Sarah)

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | **Refills** → refill the empty conditioner (as bought, or from a bulk item). | Back *In stock* with the same barcode; refill count 1. | |
| ☐ | Try to refill a shampoo bottle. | Refused: it isn't refillable. | |
| ☐ | **Where is this item?** → scan the conditioner. | Its whole journey: received, dispatched, received, used, finished, refilled. | |

---

## C. Purchases at the branch

### Step 8: Emergency purchase

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | As **Sarah**, **Emergency purchases** → request 1 × Nail Polish Remover at Kansanga with a reason. | Requested; shows the reference price if one is set. | |
| ☐ | Sarah tries to approve her own request. | Not allowed. | |
| ☐ | As **Grace**, approve it with a maximum of UGX 30,000. | Approved. | |
| ☐ | As **Sarah**, record the purchase: paid UGX 35,000, a new supplier "Kikuubo Beauty", and a photo of a receipt. | Held for an approver because it's over the maximum. Once Grace accepts it, the bottle is in Kansanga's stock with its own label, and it's flagged if above the reference price. | |
| ☐ | Request another one and record it with *no receipt*. | It asks why, and the purchase is flagged. | |

### Step 9: Client-requested purchase (Sarah)

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | **Client requests** → add "Gold hoop earrings" for a client, quoted UGX 45,000, deposit UGX 10,000. | Listed as *To buy*; balance UGX 35,000. | |
| ☐ | Mark it in (paid UGX 30,000), then collected (client paid 45,000, till receipt no.). | Collected. It never appears in stock. | |
| ☐ | As **Peter**, open Client requests. | He doesn't see Kansanga's. | |

---

## D. Checks

### Step 10: Low-stock alerts

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | As **Sarah**, open the dashboard and the bell. | Keratin Shampoo low at Kansanga. She doesn't see Ntinda's alerts. | |
| ☐ | Check `storage/logs/laravel.log`. | One low-stock email per location, to the location, its branch admin and the super admins. | |
| ☐ | Run `php artisan stock-alerts:summary`. | A daily summary: everything for Head Office, each branch only its own. | |

### Step 11: Stock take (Sarah counts, Grace approves)

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | As **Sarah**, **Stock take** → start a count at Kansanga. Scan every labelled item except one, and enter the tips. | Expected against counted, per product; the unscanned item is listed as *missing*. | |
| ☐ | Give a reason for each difference and submit. | Waiting for approval. Stock hasn't changed. | |
| ☐ | Sarah tries to approve it. | Not allowed. | |
| ☐ | As **Grace**, approve it. | The missing item is written off and Kansanga's stock is set to the count. | |

### Step 12: Item history and activity log

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | **Movement history**. | Every scan, with who, where and when. | |
| ☐ | **Activity log** as Grace, then as Sarah. | Grace sees everything. Sarah sees only Kansanga, plus her own actions. Sign-ins are listed. | |
| ☐ | Look for a way to edit or delete a log entry. | There is none. | |

---

## Reports

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | **Reports** → open each tab: losses, transfers, usage, branch comparison, stock value, movements, corrections, emergency purchases, client requests, low stock, stock takes, refills, activity. | Each shows what you did above. Date and location filters work. | |
| ☐ | Download one as Excel and one as PDF. | Both open and match the screen. | |
| ☐ | Open Reports as **Sarah**. | Only Kansanga. | |

## The link to the existing system (Grace)

| ✓ | Do | You should see | Notes |
|---|---|---|---|
| ☐ | **Existing system link** → *Send postings now*. | Every dispatch, receipt, usage, refill, purchase and stock take above is listed and **Accepted** (by the sample system). | |
| ☐ | Set `EXISTING_SYSTEM_POST_SERVICE_USAGE=false` in `.env` and run `php artisan config:clear`. Do one more service at the station. | That usage shows as **Not sent**; everything else still sends. Set it back afterwards. | |

---

## Not covered by this checklist yet

- **Workers can't request emergency purchases or record client requests.** The flow says workers do both, but the module only lets admins open those screens. A worker asks the branch admin to do it for now.
- **The real connection.** With sample data, every posting is accepted. Whether their system accepts them, and whether its stock moves exactly once, is tested with their developers in their test environment.
- **Phones and printers at the salons.** Run steps 1, 3–6 and 11 again on the actual phones, scanners and label printer before going live.
