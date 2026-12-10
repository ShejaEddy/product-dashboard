# Verification

Run `vendor/bin/sail artisan test` for backend regression checks and `vendor/bin/sail exec -T laravel.test vendor/bin/pint --test app config tests` for formatting. Backend tests refuse a non-disposable database and use synthetic data and mocked external providers.

Selection coverage includes explicit membership, no automatic enrollment when preparing or generating an agenda, retention of owner-selected tickets when eligibility changes, legacy automatic rows, carry-forward, hidden tickets, restoration, reminder due dates and retained history. The recovery test checks SQLite writer reservation, continued WAL reads and the next writer after commit.

Passing backend tests does not establish browser appearance, production QA, real email delivery, live YouTrack changes or model behavior. This backend correction includes no frontend source changes. Browser regression sources and synthetic reference images are retained for separate interface verification.
