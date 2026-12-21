<?php

/** Runs a sync from the browser: the "Sync now" button and the quiet automatic check. */
class SyncController
{
    public function run(): void
    {
        $force = ($_POST['force'] ?? '') === '1';

        if (!AutoSync::hasConnections()) {
            jsonResponse(['ok' => true, 'ran' => false, 'message' => 'No store or courier is connected yet. Add one in Settings.']);
        }

        if (!$force && !AutoSync::due()) {
            jsonResponse(['ok' => true, 'ran' => false, 'message' => 'Not due yet.']);
        }

        if ($force) {
            logActivity('manual_sync');
        }

        // A sync can take a minute. Letting go of the session file now means the rest of the app stays usable meanwhile.
        session_write_close();
        set_time_limit(300);
        ignore_user_abort(true);

        jsonResponse(['ok' => true] + AutoSync::run(getConnection()));
    }
}
