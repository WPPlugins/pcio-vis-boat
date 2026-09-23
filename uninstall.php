<?php
/**
 * Uninstall handler for PCIO VIS Boat.
 *
 * Runs when the plugin is deleted from the WordPress admin. Removes the
 * db-version option. The two custom tables (me_boat_boats, me_boat_crew) are
 * intentionally NOT dropped by default because boat records may contain
 * important club data that administrators would want to export first.
 *
 * To also drop the tables, uncomment the PCIO_VIS_Boat_DB::drop_tables() call
 * below.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'pcio_me_boat_db_version' );

// Uncomment to also drop the boat and crew tables on uninstall.
// WARNING: this permanently deletes all boat data.
//
// require_once __DIR__ . '/includes/class-pcio-vis-boat-db.php';
// PCIO_VIS_Boat_DB::drop_tables();
