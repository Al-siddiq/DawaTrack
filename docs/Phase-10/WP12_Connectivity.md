# WP12 · Backend connectivity

DawaTrack is online when the browser can reach the configured DawaTrack backend. A development computer or a local network can meet this condition without public internet access. The same rule applies to hosted shops. No localhost exemption or external service is used.

## Behaviour

- [Connectivity monitor](../../resources/js/shared/connectivity.js) runs once per document. Shop and Admin start alongside the normal page requests. A freshly served workspace can issue those requests immediately. The locked shell starts disconnected.
- The monitor calls the current origin's `GET /api/v1/health/live` without credentials, redirects or cache. It expects the DawaTrack success envelope with `data.status` equal to `ok`. The five-second limit includes reading the body. An unrelated HTML page cannot confirm a successful connection.
- Browser online and offline events, focus, foreground return and manual checks request a fresh probe. Simultaneous checks share one request. A fresh API reply supersedes an older probe. Visible idle pages check after 60 seconds without evidence. Unreachable pages retry after 5, 10, 20, 30 and then 60 seconds. Hidden pages suspend monitoring and resume on return.
- [API client](../../resources/js/api/http-client.js) and device status checks supply connection evidence. A timeout or network error requests confirmation. Cancelling a form request does not take the shop offline. A rejected or failed API request retains its own authentication, validation, throttling or service error. A health HTTP error shows a service warning and pauses sending until a successful check or valid success reply. Health does not test the database, subscription, user permissions or device trust.
- Shop, owner and platform workspaces show **Check connection** when a connection needs attention. Reconnection wakes eligible foreground senders. A manual send also checks immediately. The [sender](../../resources/js/shared/operation-sender.js) still negotiates authority and honours the existing delivery order, retry windows and outcome checks. The monitor never creates, repeats or confirms a transaction.
- [Locked startup](../../resources/pwa/unlock.js) locks on confirmed recovery and offers a link back to the shop. The original authorised user must return to the workspace to send work. The service worker only caches the protected public assets. The monitor is included in the generated integrity list. Keep the worker and assets together on deployment.

## Local verification

1. Use the same shop address and port throughout. Save any open forms, close all tabs and installed windows for that address after the update, then reopen it. Keep IndexedDB and all pending work.
2. With the local web server and database running, disconnect the PC from public internet. Open the shop and check the sales form and reports. They should remain available within the user's permissions. Check the health response under the same shop address if necessary.
3. Stop only the local test web server. A failed API call, focus event or idle check should reveal the loss. Allow up to 60 seconds plus the probe timeout on an idle page. Check that an online-only action is blocked. Previously authorised offline work remains subject to the PIN, grant and existing rules.
4. On a prepared test installation, record one permitted offline sale. Retain its reference. Restart the server without changing the network. Wait for the retry or use **Check connection**. From the locked page choose **Connection is back. Open your shop** and sign in if prompted.
5. Send any waiting work as its original user. Check one receipt, one stock deduction and the correct cash effect after two refreshes. Never re-enter a waiting sale.
6. Repeat with a suspended or restricted test account and verify that connectivity confers no additional authority. A permission denial or server error must not be treated as permission to work offline.

## Engineering evidence

Run from the repository root after `npm run build:assets`.

- `node tests/contracts/phase10-connectivity.mjs` checks the timer sequence, visibility, caller cancellation, timeouts, stale probes, error statuses, unexpected HTML, lost replies, sender recovery and the generated asset hashes.
- `node tests/contracts/wp2-ui.mjs` uses jsdom and the current sales UI. It verifies that a browser offline hint alone leaves editing enabled and an actual backend failure disables online saving.
- `python tests/phase10/origins.py` uses Playwright and Chromium. It mounts the shared workspace shell on two loopback addresses, overrides the browser hint and interrupts local HTTP responses. Both addresses passed detection, recovery without a network event, locked restart, return link and private route isolation.

These results are local simulations. The real PC, Android devices, intended HTTPS hosts and full business reconciliation remain field checks.
