<?php

// retry_after MUST exceed the longest job $timeout (RunDatabaseSyncJob/RunDriveSyncJob 1800s,
// CommitIngestionJob 1200s). At the former 90s a long-running job was re-released to the
// queue and executed a second time concurrently while the first was still working.
declare(strict_types=1);
return ["default" => env("QUEUE_CONNECTION", "database"), "connections" => ["sync" => ["driver" => "sync"], "database" => ["driver" => "database", "table" => "jobs", "queue" => "default", "retry_after" => (int) env("QUEUE_RETRY_AFTER", 2000)]]];
