# Purchase recovery development checks · 2026-12-12

## Scope

A fresh plan click now has its own selection action. Opening a saved link
does not itself authorize another purchase. A top-up replay recovers its
owned result. A compatible gateway can supply a resume URL and bind an
explicit retry to the latest failed attempt. The wallet reads native ledger
evidence. A confirmed credit refreshes the page once via GET. This work
does not modify native debit, refund, callback, receipt approval or issuance.

## Evidence

- PHP 8.5, Node and Python validation, migration using a private temporary
  directory outside Git, archive inclusion and repeatability checks passed.
- Nine WordPress fixture suites covered account authentication and rendering,
  received views, receipt permissions, template scope, cart, UI, order
  contacts and display formatting. Synthetic data only. The mock bank used
  signed fixture responses. HTTP, mail and background dispatch were blocked.
- A previously paid selection recovered on navigation. Explicit selection of
  either the same plan or another plan produced a fresh intent. For ten plans
  with three method candidates, calls to inspect table status and indexes
  during quantity-limit calculation fell from 420 + 140 to 240 + 80. This
  is a query count for this operation only.
- In WooCommerce with native TeraWallet, a 200000 IRT top-up kept one order
  when a cancelled form was replayed. One authorized retry brought the bank
  start count to two. A repeated verification left one credit. Late credit
  worked with both order storage modes. The native top-up idempotency
  lifetime still applies. Historical rows without a reverse order reference
  rely on the native order pointer and, where available, the gateway's
  previously recorded credit ID.
- With a 250000 IRT plan and 70000 available, automatic deduction left
  180000 to pay. With automatic deduction disabled, the total was 250000
  until a manual share of 40000 brought it to 210000. Both native timings
  were exercised on disposable orders with the existing Bridge. Cancellation
  and retry followed by repeated verification produced one debit. Full
  wallet payment left 50000 from 300000. BACS entered on-hold. With
  TeraWallet absent the ordinary online total stayed at 250000.
- Chromium fixtures exercised the wizard at seven widths and account
  spacing at thirteen widths between 320 and 1440 px. Native coupon removal
  generated one request for click, Enter and Space with and without the
  wallet row. Polling fixtures covered link changes and session expiry.
  Chromium at 390 and 1280 px also confirmed one dashboard GET after a
  credited status, including when the original URL contained a fragment.

## Remaining checks

The test database used a synthetic provider qualification and no live funds.
No production customer, real SMS, bank, provisioning panel, or scheduled
traffic was used. These ordinary-path tests do not validate the independent
Bridge debit/refund fixes under database faults. Repeat them alongside
those fault tests, ownership checks, and a monitored queue run on an
authorized staging instance before promoting the changes. Preserve all
existing order journals on rollback.
