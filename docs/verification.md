# Verification

Run `vendor/bin/sail artisan test` for backend regression checks and `vendor/bin/sail exec -T laravel.test vendor/bin/pint --test app config tests` for formatting. Backend tests refuse a non-disposable database and use synthetic data and mocked external providers.

Selection coverage includes explicit membership, no automatic enrollment when preparing or generating an agenda, retention of owner-selected tickets when eligibility changes, legacy automatic rows, carry-forward, hidden tickets, restoration, reminder due dates and retained history. The recovery test checks SQLite writer reservation, continued WAL reads and the next writer after commit.

Passing backend tests does not establish browser appearance, production QA, real email delivery, live YouTrack changes or model behavior. Browser regression sources and synthetic reference images are retained for interface verification.


Standup regression coverage includes reporter ownership despite urgency, PR notifications, failed findings or old manual selection; current developer ownership evidence for triage; unchanged saved history; active agenda, picker, carry-forward and reminder filtering; quoted comments; healthy testing progress; and fresh versus quiet PR-review notifications. Ticket-card checks cover current status, reporter and source timestamps. Backend assertions use synthetic providers; responsive English/German card appearance was checked separately in an isolated headless browser.
