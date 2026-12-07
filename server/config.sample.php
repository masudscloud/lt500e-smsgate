<?php
/*
 * SMS Gateway server - configuration
 * Copy this file to config.php and fill in your database details.
 */

return [
	// MySQL / MariaDB connection
	'db_dsn'  => 'mysql:host=localhost;dbname=smsgate;charset=utf8mb4',
	'db_user' => 'smsgate',
	'db_pass' => 'change-me',

	// Time zone used to display dates in the dashboard
	'timezone' => 'Asia/Dhaka',

	// Allowed clock difference between router and server (seconds)
	'max_clock_skew' => 300,

	// Re-send a job to the router if it was picked up but not confirmed
	// within this many seconds (e.g. the router rebooted)
	'job_retry_after' => 300,
];
