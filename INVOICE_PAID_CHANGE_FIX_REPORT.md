# Report: Sales Invoice — Paid / Change Display Fix

**Date:** 30/11/2026
**Reported by:** User (via invoice screenshot — INV-0003, Three Stars Medical)
**Status:** ✅ Fixed (display level) | ⏳ Live testing pending (DB password issue)

---

## 1. Issue (Masla)

User ne **10,000** cash pay kiya jabke bill ka total **9,000** tha.

**Expected (user ki soch):**
- Paid: 10,000
- 1,000 bacha (change / remaining)

**Actual invoice print me aa raha tha:**
```
Net Payable        9,000.00
Paid               9,000.00   ← 10,000 paid kiye, phir bhi 9,000
Remaining / Due       0.00
```
Yaani 1,000 extra paise invoice par kahin nahi dikh rahe the.

---

## 2. Root Cause (Jari wajah)

### A) Controller paid amount ko bill par cap kar deta hai

`app/Http/Controllers/SaleController.php` — line 1444-1450 (sale store logic):

```php
$sale->cash = $request->cash ?? 0;
$sale->change = ($sale->cash - $sale->total_net);          // 10,000 - 9,000 = 1,000
$initialPaid = min($sale->total_net, cash + card);          // min(9,000, 10,000) = 9,000 ← cap
$sale->paid_amount = $initialPaid;                          // 9,000 save hua
$sale->due_amount  = max(0, $sale->total_net - $initialPaid); // 0
```

- Extra 1,000 **`change`** column me store hui (system isse "customer ko wapas diya gaya change" maanta hai — `TransactionService.php` line 84-99 me ye cash-out entry ke roop me bhi post hoti hai).
- `paid_amount` **hamesha bill se kam ya barabar** hota hai — isliye invoice par 9,000 hi aata hai.

### B) Invoice print view me Change ki row hi nahi thi

`resources/views/admin_panel/sale/saleinvoice.blade.php` summary table me sirf:

```
Net Payable → Paid → Remaining / Due
```

`$sale->change` (1,000) kahin display hi nahi hota tha. Isliye user ko laga paise gayab ho gaye.

---

## 3. Fix Applied (Kya badla)

**File:** `resources/views/admin_panel/sale/saleinvoice.blade.php`
**Section:** Summary totals table (approx. line 1364-1416)

### Change 1 — Naye variables (`@php` block)

```php
$changeAmt = max(0, (float)($sale->change ?? 0));
// Actual cash/card received from customer
$receivedAmt = (float)($sale->cash ?? 0) + (float)($sale->card ?? 0);
if ($receivedAmt <= 0) {
    $receivedAmt = $paidAmt + $changeAmt;   // fallback for old/edited records
}
```

### Change 2 — Paid row ab actual received amount dikhata hai

```diff
- {{ number_format($paidAmt, 2) }}       // 9,000 (capped)
+ {{ number_format($receivedAmt, 2) }}   // 10,000 (cash + card)
```

### Change 3 — Nayi "Change" row (sirf jab change > 0)

```blade
@if($changeAmt > 0)
<tr>
    <td>Change</td>
    <td class="text-end font-monospace" style="color: #dc2626;">
        -{{ number_format($changeAmt, 2) }}
    </td>
</tr>
@endif
```

---

## 4. Before vs After

**Pehle:**
```
Net Payable        9,000.00
Paid               9,000.00
Remaining / Due       0.00
```

**Ab:**
```
Net Payable        9,000.00
Paid              10,000.00
Change            -1,000.00   ← red color me
Remaining / Due       0.00
```

**Behaviur matrix:**

| Scenario | Paid row | Change row | Remaining |
|---|---|---|---|
| 10,000 diye, bill 9,000 | 10,000.00 | -1,000.00 | 0.00 |
| 5,000 diye, bill 9,000 (partial) | 5,000.00 | hide ❌ | 4,000.00 |
| Exact 9,000 diye | 9,000.00 | hide ❌ | 0.00 |
| Previous balance wali sale | received | -1,000 (agar ho) | Closing Balance row |

---

## 5. Kya NAHI badla (Scope control)

| Cheez | Status |
|---|---|
| Database (`sales.paid_amount`, `due_amount`, `change`) | ❌ Untouched — 9,000/0/1,000 waisa hi saved hai |
| Accounting entries (`TransactionService` receipt voucher) | ❌ Untouched — change abhi bhi cash-out entry hai |
| Sale save logic (`SaleController`) | ❌ Untouched — `min()` cap waisa hi hai |
| Reports / customer ledger | ❌ Untouched — koi financial impact nahi |
| Sirf **invoice print view** (display) | ✅ Changed |

> Note: Change row "money returned to customer" ke concept par hai (POS wala cash change). Agar aap chahte hain ki extra 1,000 **customer ka advance/credit** ban jaye, to wo alag feature hoga (controller + ledger + invoice dono changes chahiye).

---

## 6. Verification (Test status)

| Check | Status |
|---|---|
| Blade syntax compile (`php artisan view:cache`) | ✅ Passed |
| Compiled views cleared (`php artisan view:clear`) | ✅ Done |
| Live invoice page test (browser me print preview) | ⏳ Pending — DB password missing |

---

## 7. Pending Issue (Abhi khula hua)

**Database password `.env` me khali hai:**

```
DB_DATABASE=yasir-pipe
DB_USERNAME=vahla
DB_PASSWORD=          ← EMPTY
```

- `php artisan migrate` run karne par error aaya:
  `SQLSTATE[HY000] [1045] Access denied for user 'vahla'@'localhost'`
- **Next step:** DB password `.env` me daalo, phir `php artisan migrate` + invoice live test hoga.

---

## 8. Files Changed

| File | Change |
|---|---|
| `resources/views/admin_panel/sale/saleinvoice.blade.php` | Paid row = received amount; nayi Change row (+19 lines) |

**Git status:** `git diff` me yehi ek view file change hai (vendor/composer files composer autoload ke hain, wo auto-generated hain).
