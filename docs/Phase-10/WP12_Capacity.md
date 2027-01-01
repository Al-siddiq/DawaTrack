# WP12 measurements and fixture ledger

1 January 2027 · main 31e1837f with WP12 changes in this review · [reproduction](WP12_Lab.md) · [WP1 budgets](WP1_Verification.md)

## Browser

Debian 13 x86-64 sandbox reporting AMD EPYC 9V74, nine visible processors and 10,206,448 KiB memory. Headless Chromium 133.0.6943.0 at 360 × 720. Each trial used a fresh browser profile, one synthetic user and one installation, 1,000 products, 200 customers and 100 open bills. The client staged 50-row pages. An in-process peer delayed each response by 200 ms plus JSON request and response bytes divided by 125,000 bytes/second. This models a 1 Mbps connection. It excludes packet loss, TLS, server processing and rate limits.

| Trial | Snapshot JSON bytes | Download through ack | Confirmation p95 | Origin usage after queue | 100 sends through refresh and ack |
|---|---:|---:|---:|---:|---:|
| 1 | 196,033 | 15.383 s | 62.6 ms | 1,672,417 B | 32.638 s |
| 2 | 196,033 | 16.663 s | 73.3 ms | 1,666,515 B | 35.092 s |
| 3 | 196,033 | 18.262 s | 96.8 ms | 1,675,140 B | 33.832 s |

Each run saved 100 independent ₦1 transfer expenses while offline, timed confirm after draft save, and checked unique IDs, sequential delivery, 100 terminal records, no residual overlay and no pending acknowledgement. Storage is the browser's origin estimate before worker installation. JSON size excludes headers. Cold launch after browser shutdown to a locked profile option took 693 ms including browser startup. Twenty subsequent visits had a nearest-rank p95 of 366 ms. The first harness using browser offline emulation timed out waiting for the profile. Repeating with the server refusing connections exercised the actual fallback.

The synthetic timings fall inside the proposed 500 ms, 5 s and 300 s budgets. **Field capacity is unverified.** The real push and outcome budget is 30 requests per minute. A queue of 100 needs multiple windows. Do not extrapolate these drain times. No production bootstrap ceiling was set. Repeat against the deployed baseline on an affordable Android and desktop with two installations and real network loss.

## MySQL 8.4.13

Separate PHP 8.4.28 / CI4 4.7.3 service run on the same host. Loopback TCP, 96 MiB InnoDB buffer pool, binary logging disabled. The seed was restored into an empty database. P and Q are two active device identities under the North shop owner. South is an independent tenant and shop with one stock item. P initially downloaded 1,000 products and 200 customers, no bills, 197,438 JSON data bytes in 270.7 ms. P submitted 100 one-unit ₦1,000 credit sales, an outcome lookup and an identical retry in 5,159 ms. With 100 bills, P downloaded 219,255 bytes in 352.3 ms and Q 219,242 bytes in 374.0 ms. Both acknowledged 500. Times include service calls and page encoding, exclude HTTP and browser rendering. The client and MySQL runs used different operations and cannot be added together.

| Evidence | North | South |
|---|---|---|
| Posted sales / accepted receipts | 100 / 100 | 0 / 0 |
| Sales, credit and outstanding debt | ₦100,000.00 each | ₦0.00 |
| Payments, collections, financial movements | 0 rows | 0 rows |
| Stock | 10,000.0000 − 100.0000 = 9,900.0000 | 10.0000 unchanged |
| Cost of goods sold | ₦50,000.00 | No sale |
| Audit | 100 distinct posted sale operations, two grant issues | No events |
| Change feed | 100 sales, 100 receivables, 100 movements, 100 positions, 100 tenant-wide customer changes | 0 |
| Pushed / delivered / acknowledged | P 100 / 500 / 500, Q 0 / 500 / 500 | No device |

Both SalesReportQuery results agreed. The first ledger check expected all 500 changes under the shop. Separating the 100 tenant-wide customer rows reconciled the difference. In the earlier run P had not refreshed after posting. The final run explicitly refreshed both devices. No count was finalized in this sales fixture. Separate SQLite control tests checked a late association against unchanged finalized evidence.

MySQL EXPLAIN for device prefix count/min/max selected uq_sync_device_sequence, ref access, estimate 100, covering index. Generation 1, tenant 1 and shop 1 or tenant-wide changes over positions 401–500 used PRIMARY range with filtering, estimate 100. Two SQL sessions held tenant 1 FOR UPDATE for 1.2 seconds and requested tenant 2 then tenant 1 in a second transaction after a short delay. Observed waits including statement overhead were 1.356 ms and 955.476 ms respectively. This is a controlled lock probe, not a simultaneous checkout benchmark.

In the second restore only receipt 50 was omitted from the export. The recovery run retired the old generation, activated a new UUID, rotated P's proof and issued a new grant. Sequence 49 matched, 50 required review, last remained 100 and continuity was false. All 100 sales and 99 receipts survived without a new post.
