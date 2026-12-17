<?php

//  this updates users from the forum into the AWS database so we can send distance notifications
// xport_users.php creates them, but if they change their prefs we need to update it

// include forum config file for DB info
include "settings.php";
include ($configPath);
include "xport_functions.php";
include "pnp_db.php";

echo "Environment: $environment";
newline();

// define the prefix of each log message
$logType = '[user update]';

// define tables, we could use phpbb's constants.php but unsure how that will work with upgrade
$table_users = 'phpbb_users';
$table_users_details = 'vw_volunteers';  // view with location data
$table_aws_users = 'pnp_users' ; // table in AWS that holds replicated topic data, but only columns we need
$table_notif = 'pnp_trip_notif_status' ; // table that knows if we sent a notif to a user for a topic yet

// Get list of users from forum that have recent activity
// Run sql update on AWS with latest info

//get start time to see how long this takes for logging
$startTS = microtime(true);
echo "Start microtime: $startTS";
newline();

/**
 * @param string $userIds
 * @param mysqli $f_mysqli
 * @param false|mysqli $aws_mysqli
 * @param string $table_users_details
 * @param string $table_aws_users
 * @param string $f_server
 * @param string $f_database
 * @return array|void
 */
function update_users(string $userIds, mysqli $f_mysqli, mysqli $aws_mysqli, string $table_users_details, string $table_aws_users, string $f_server, string $f_database)
{
	echo "Updating users: $userIds\n";

	$rowsSuccessCounter = 0;
	$queryRecentActiveUsersForum = "SELECT last_visit, user_id, user_email, user_regdate, username, pf_flying_radius, " .
		" pf_foster_yn, pf_pilot_yn, apt_id, apt_name, zip, COALESCE(lat,0) as lat , COALESCE(lon,0) as lon, " .
		" city, state, CURRENT_TIMESTAMP, user_inactive_reason " .
		" FROM $table_users_details " .
		" WHERE user_id IN ($userIds) " .
		" ORDER BY user_id ";
	echo "queryRecentActiveUsersForum: $queryRecentActiveUsersForum";
	newLine();
	$result = $f_mysqli->query($queryRecentActiveUsersForum); //  or die ($f_mysqli->error);

	if (!$result) {
		echo logEvent("Error: $f_mysqli->error for query: $queryRecentActiveUsersForum , exiting.");
		exit();
	} else {

		$rowsReturned = $result->num_rows;
		echo nl2br("Rows returned: $rowsReturned \n");

		while ($row = $result->fetch_assoc()) {
			$userId = $row['user_id'];
			$lastVisit = $row['last_visit'];
			$userEmail = $f_mysqli->real_escape_string($row['user_email']);
			$userRegdate = $row['user_regdate'];
			$username = $f_mysqli->real_escape_string($row['username']);
			$userInactiveReason = $row['user_inactive_reason'];
			$flyingRadius = $row['pf_flying_radius'];
			$foster = $row['pf_foster_yn'];
			$pilot = $row['pf_pilot_yn'];
			$aptId = $row['apt_id'];
			$aptName = $f_mysqli->real_escape_string($row['apt_name']);
			$zip = $row['zip'];
			$lat = $row['lat'];
			$lon = $row['lon'];
			$city = $f_mysqli->real_escape_string($row['city']);
			$state = $row['state'];
			$currentTimestamp = $row['CURRENT_TIMESTAMP'];
			echo logEvent("Next user_id from forum: $userId");
			newLine();

			// update user in AWS

			$queryUpdate = " UPDATE $table_aws_users " .
				" SET last_visit = '$lastVisit', user_email = '$userEmail', user_regdate = '$userRegdate', " .
				" username = '$username', pf_flying_radius = '$flyingRadius', " .
				" pf_foster_yn = '$foster', pf_pilot_yn = '$pilot', apt_id = '$aptId', apt_name = '$aptName'," .
				" zip = '$zip', lat = '$lat', lon = '$lon', " .
				" location_point = ST_GeomFromText('POINT($lon $lat)'), city = '$city', state = '$state', " .
				" updated_source_ts = '$currentTimestamp' , user_inactive_reason = $userInactiveReason " .
				" WHERE user_id = $userId and source_server = '$f_server' and source_database = '$f_database'; ";

			$updateResult = $aws_mysqli->query($queryUpdate); // or die ($aws_mysqli->error);
			$rowsAffected = $aws_mysqli->affected_rows;

			if (!$updateResult) {
				echo logEvent("Error: $aws_mysqli->error for update: $queryUpdate");
			} elseif ($rowsAffected == 0) {
				// handle if we don't update a user. Usually means they arent in AWS for some reason.
				echo logEvent("Error: Updated 0 rows for $username / id $userId / affected $rowsAffected");
				newLine();
				echo logEvent("Update query was: $queryUpdate");
				// if $rowsAffected = 0, we'll insert the user below, out of this if
			} else {
				echo logEvent("Successful update for $username / id $userId / affected $rowsAffected");
				// echo logEvent("Success: $queryUpdate");
				$rowsSuccessCounter = $rowsSuccessCounter + 1;
			}

			newLine();

			// if the user wasn't updated, let's insert them. sometimes we have users that fell out of the initial insert
			// this insert comes from xport_user.php
			if ($rowsAffected == 0) {
				// insert user into AWS
				$insertFields = " user_id, last_visit, user_email, user_regdate, username, pf_flying_radius, " .
					" pf_foster_yn, pf_pilot_yn, apt_id, apt_name, zip, lat, lon, location_point, " .
					" city, state, updated_source_ts, source_server, source_database, user_inactive_reason ";
				$queryInsert = " INSERT INTO $table_aws_users ($insertFields) VALUES " .
					" ( $userId, '$lastVisit', '$userEmail', '$userRegdate', '$username', '$flyingRadius', " .
					" '$foster', '$pilot', '$aptId', '$aptName', '$zip', '$lat', '$lon', " .
					" ST_GeomFromText('POINT($lon $lat)'), '$city', '$state', '$currentTimestamp', " .
					" '$f_server', '$f_database', $userInactiveReason); ";

				$insertResult = $aws_mysqli->query($queryInsert); // or die ($aws_mysqli->error);

				if (!$insertResult) {
					echo logEvent("Error: $aws_mysqli->error for insert: $queryInsert");
				} else {
					echo logEvent("Successful insert to $username / id $userId");
					$rowsSuccessCounter = $rowsSuccessCounter + 1;
				}

				newLine();
			}

		} // end while
	}
	return array($rowsSuccessCounter, $rowsReturned);
}

$rowsSuccessCounter = 0;
$rowsReturned = 0;
$outdatedUserIds = [];

$queryOutdatedAWSUsers = "select user_id " .
	" from $table_aws_users " .
	" where updated_ts < date_add(CURRENT_TIMESTAMP, INTERVAL -23 HOUR) " .
	" and source_server = '$f_server' and source_database = '$f_database' " .
	" order by updated_ts";

echo $queryOutdatedAWSUsers;
newLine();

$outdatedResult = $aws_mysqli->query($queryOutdatedAWSUsers);
if(!$outdatedResult) {
	echo logEvent("Error: $aws_mysqli->error for query: $queryOutdatedAWSUsers , exiting.");
	exit();
} else {
	while($row = $outdatedResult->fetch_assoc()){
		$outdatedUserIds[] = $row['user_id'];
	}
}

$queryRecentActiveUsersForum = "SELECT user_id " .
	" FROM $table_users_details " .
	" WHERE last_visit > date_add(CURRENT_TIMESTAMP, INTERVAL -3 HOUR)" .
	" ORDER BY user_id";

$result = $f_mysqli->query($queryRecentActiveUsersForum);
if(!$result) {
	echo logEvent("Error: $f_mysqli->error for query: $queryRecentActiveUsersForum , exiting.");
	exit();
} else {
	while($row = $result->fetch_assoc()){
		$outdatedUserIds[] = $row['user_id'];
	}
}

if (count($outdatedUserIds) > 0) {
	// Remove any duplicates.
	$outdatedUserIds = array_unique($outdatedUserIds);

	// Work on 500 at a time.
	$chunks = array_chunk($outdatedUserIds, 500);
	foreach ($chunks as $chunk) {
		$userIds = implode(',', $chunk);
		list($success, $returned) = update_users($userIds, $f_mysqli, $aws_mysqli, $table_users_details, $table_aws_users, $f_server, $f_database);
		$rowsSuccessCounter += $success;
		$rowsReturned += $returned;
	}
}

$endTS = microtime(true);
echo "Ending microtime: $endTS";
newline();
$durationTime = round($endTS - $startTS, 2);
echo logEvent("Duration: $durationTime seconds for $rowsSuccessCounter rows (rows returned from forum: $rowsReturned)");
newLine();

// function logStathat($stathatAccount, $statName, $statValue, $statType, $environment)
logStathat($stathatAccount, 'notifUsersUpdated', $rowsSuccessCounter, 'value', $environment);

// close connections
$f_mysqli->close();
$aws_mysqli->close();

?>
