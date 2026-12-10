# Local operations

Use the Docker/Sail commands in the setup README. Keep `.env`, APP_KEY, credentials, pairing tokens, SQLite databases and all private storage outside Git. Back up the database with `vendor/bin/sail artisan dashboard:backup` before upgrades; preserve the matching APP_KEY securely.

This is a local, single-owner application. Public registration is disabled. Configure your own integrations in Settings. No credentials or owner data are included in this repository.

After backend changes, run `vendor/bin/sail artisan test`, then `vendor/bin/sail artisan queue:restart` to reload an idle worker. Build assets only when frontend sources change. Do not reset an established database or regenerate its APP_KEY.

Standup tickets are included only after an explicit owner selection. Suggestions do not automatically enter the agenda. Open standup selects today's Kigali date. Hide for today removes a selected ticket from today's agenda; Return to today restores it. Existing unfinished decisions carry forward without changing YouTrack.

SQLite uses WAL, a ten-second busy timeout and IMMEDIATE transactions. Readers can continue while the writer is reserved; competing writers wait. Keep transactions short. Rollback restores matching prior source and restarts the worker, preserving newer data and private files. No migration accompanies this selection correction.

The add button reads “Add selected tickets” in English and German. On today’s Kigali meeting, Hide for today appears directly in each ticket action row. Hidden tickets are shown above the discussion list with a visible Return to today action. Dated meeting history does not show today-only hide actions. Deploy the matching views and language catalogs and reload the dashboard; rollback restores those files without changing saved topics or hidden preferences.
