<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST endpoints for harbour management.
 *
 *   GET  /boat/harbours          list all harbours — public, non-personal
 *                                reference data (marina names + coordinates)
 *                                needed by the public sign-up harbour picker.
 *   POST /boat/harbours          create a new harbour — requires vis_boat_manage.
 *   GET  /boat/harbour-members   harbours with member names/numbers for the map —
 *                                requires vis_member (personal data).
 */
class PCIO_VIS_Boat_Harbours_Rest {

	public function register(): void {
		$ns = PCIO_VIS_REST_NS;

		register_rest_route( $ns, '/boat/harbours', [
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'list_harbours' ],
				// Public: harbour names + coordinates only, no personal data. The
				// anonymous sign-up form needs this list to power the home-harbour
				// picker before the visitor has an account.
				'permission_callback' => '__return_true',
			],
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'create_harbour' ],
				'permission_callback' => [ $this, 'can_manage' ],
				'args'                => [
					'name' => [ 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ],
					'lat'  => [ 'type' => 'number', 'required' => true ],
					'lon'  => [ 'type' => 'number', 'required' => true ],
				],
			],
		] );

		register_rest_route( $ns, '/boat/harbour-members', [
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => [ $this, 'list_harbour_members' ],
			'permission_callback' => [ $this, 'can_view_members' ],
		] );
	}

	// ── Permissions ───────────────────────────────────────────────

	/** Only staff with the boat-register capability may create shared harbours. */
	public function can_manage(): bool {
		return current_user_can( 'vis_boat_manage' );
	}

	/** Harbour-member data exposes member names/numbers — members only. */
	public function can_view_members(): bool {
		return current_user_can( 'vis_member' );
	}

	// ── Handlers ──────────────────────────────────────────────────

	public function list_harbours(): WP_REST_Response {
		return new WP_REST_Response( PCIO_VIS_Boat_Harbours_DB::get_all(), 200 );
	}

	public function create_harbour( WP_REST_Request $req ): WP_REST_Response {
		$name = substr( sanitize_text_field( (string) $req->get_param( 'name' ) ), 0, 128 );
		$lat  = (float) $req->get_param( 'lat' );
		$lon  = (float) $req->get_param( 'lon' );

		if ( '' === $name ) {
			return new WP_REST_Response( [ 'message' => __( 'Harbour name is required.', 'pcio-vis-boat' ) ], 400 );
		}
		if ( $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180 ) {
			return new WP_REST_Response( [ 'message' => __( 'Invalid coordinates.', 'pcio-vis-boat' ) ], 400 );
		}

		$id = PCIO_VIS_Boat_Harbours_DB::create( $name, $lat, $lon );
		if ( ! $id ) {
			return new WP_REST_Response( [ 'message' => __( 'Could not save harbour.', 'pcio-vis-boat' ) ], 500 );
		}

		return new WP_REST_Response( PCIO_VIS_Boat_Harbours_DB::get( $id ), 201 );
	}

	public function list_harbour_members(): WP_REST_Response {
		return new WP_REST_Response( PCIO_VIS_Boat_Harbours_DB::get_harbour_members(), 200 );
	}
}
