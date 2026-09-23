<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST controller for PCIO VIS Boat (namespace pcio-vis/v1).
 *
 * Admin (vis_boat_manage)
 *   GET    /boat/boats                          all boats
 *   POST   /boat/boats                          create boat
 *   GET    /boat/boats/{id}                     single boat
 *   PUT    /boat/boats/{id}                     update boat fields
 *   DELETE /boat/boats/{id}                     delete boat + crew
 *   GET    /boat/boats/{id}/crew                crew list for a boat
 *   POST   /boat/boats/{id}/crew                add crew member
 *   DELETE /boat/boats/{id}/crew/{mid}          remove crew member
 *
 * Member / Admin
 *   GET    /boat/member/{member_id}             boats for a member (owner or crew)
 */
class PCIO_VIS_Boat_Rest {

	public function register(): void {
		$ns = PCIO_VIS_REST_NS;

		register_rest_route( $ns, '/boat/boats', [
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'list_boats' ],
				'permission_callback' => [ $this, 'can_manage' ],
			],
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'create_boat' ],
				'permission_callback' => [ $this, 'can_manage' ],
			],
		] );

		register_rest_route( $ns, '/boat/boats/(?P<id>\d+)', [
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_boat' ],
				'permission_callback' => [ $this, 'can_manage' ],
				'args'                => [ 'id' => self::id_arg() ],
			],
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'update_boat' ],
				'permission_callback' => [ $this, 'can_manage' ],
				'args'                => [ 'id' => self::id_arg() ],
			],
			[
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => [ $this, 'delete_boat' ],
				'permission_callback' => [ $this, 'can_manage' ],
				'args'                => [ 'id' => self::id_arg() ],
			],
		] );

		register_rest_route( $ns, '/boat/boats/(?P<id>\d+)/crew', [
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'list_crew' ],
				'permission_callback' => [ $this, 'can_manage' ],
				'args'                => [ 'id' => self::id_arg() ],
			],
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'add_crew' ],
				'permission_callback' => [ $this, 'can_manage' ],
				'args'                => [ 'id' => self::id_arg() ],
			],
		] );

		register_rest_route( $ns, '/boat/boats/(?P<id>\d+)/crew/(?P<mid>\d+)', [
			[
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => [ $this, 'remove_crew' ],
				'permission_callback' => [ $this, 'can_manage' ],
				'args'                => [ 'id' => self::id_arg(), 'mid' => self::id_arg() ],
			],
		] );

		// Member view: returns all boats where the given member is owner or crew.
		// Accessible by admins and by the member themselves (matched via WP user link).
		register_rest_route( $ns, '/boat/member/(?P<member_id>\d+)', [
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'member_boats' ],
				'permission_callback' => [ $this, 'can_view_member' ],
				'args'                => [ 'member_id' => self::id_arg() ],
			],
		] );

		// Member self-service: a vis_member may update their own boat's details.
		register_rest_route( $ns, '/boat/my-boat/(?P<id>\d+)', [
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'update_my_boat' ],
				'permission_callback' => [ $this, 'can_edit_own_boat' ],
				'args'                => [ 'id' => self::id_arg() ],
			],
		] );
	}

	private static function id_arg(): array {
		return [
			'validate_callback' => static fn( $v ) => is_numeric( $v ),
			'sanitize_callback' => 'absint',
		];
	}

	// ── Permissions ───────────────────────────────────────────────

	public function can_manage(): bool {
		return current_user_can( 'vis_boat_manage' );
	}

	/** Member may update only their own boat (verified by owner_member_id). */
	public function can_edit_own_boat( WP_REST_Request $req ): bool {
		if ( ! current_user_can( 'vis_member' ) || ! class_exists( 'PCIO_VIS_Roles_DB' ) ) {
			return false;
		}
		$member_id = PCIO_VIS_Roles_DB::get_member_id_by_wp_user( get_current_user_id() );
		if ( ! $member_id ) {
			return false;
		}
		$boat = PCIO_VIS_Boat_DB::get_boat( (int) $req->get_param( 'id' ) );
		return $boat && (int) $boat['owner_member_id'] === $member_id;
	}

	/**
	 * Admins may view any member's boats; a logged-in member may view their own.
	 */
	public function can_view_member( WP_REST_Request $req ): bool {
		if ( current_user_can( 'vis_boat_manage' ) ) {
			return true;
		}
		if ( ! is_user_logged_in() || ! class_exists( 'PCIO_VIS_Roles_DB' ) ) {
			return false;
		}
		$link = PCIO_VIS_Roles_DB::get_by_wp_user( get_current_user_id() );
		return $link && (int) ( $link['member_id'] ?? 0 ) === (int) $req->get_param( 'member_id' );
	}

	// ── Handlers: boats ───────────────────────────────────────────

	public function list_boats(): WP_REST_Response {
		$boats = PCIO_VIS_Boat_DB::get_boats();
		return new WP_REST_Response( array_map( [ $this, 'enrich_boat' ], $boats ), 200 );
	}

	public function get_boat( WP_REST_Request $req ): WP_REST_Response {
		$boat = PCIO_VIS_Boat_DB::get_boat( (int) $req->get_param( 'id' ) );
		if ( ! $boat ) {
			return new WP_REST_Response( [ 'message' => __( 'Boat not found.', 'pcio-vis-boat' ) ], 404 );
		}
		return new WP_REST_Response( $this->enrich_boat( $boat ), 200 );
	}

	public function create_boat( WP_REST_Request $req ): WP_REST_Response {
		$body            = (array) $req->get_json_params();
		$owner_member_id = absint( $body['owner_member_id'] ?? 0 );
		if ( ! $owner_member_id ) {
			return new WP_REST_Response(
				[ 'message' => __( 'An owner member ID is required.', 'pcio-vis-boat' ) ],
				422
			);
		}
		$id = PCIO_VIS_Boat_DB::create_boat( $owner_member_id, $body );
		if ( ! $id ) {
			return new WP_REST_Response(
				[ 'message' => __( 'Could not create the boat. Please try again.', 'pcio-vis-boat' ) ],
				500
			);
		}
		return new WP_REST_Response( $this->enrich_boat( PCIO_VIS_Boat_DB::get_boat( $id ) ), 201 );
	}

	public function update_boat( WP_REST_Request $req ): WP_REST_Response {
		$id   = (int) $req->get_param( 'id' );
		$body = (array) $req->get_json_params();
		if ( ! PCIO_VIS_Boat_DB::get_boat( $id ) ) {
			return new WP_REST_Response( [ 'message' => __( 'Boat not found.', 'pcio-vis-boat' ) ], 404 );
		}
		PCIO_VIS_Boat_DB::update_boat( $id, $body );
		return new WP_REST_Response( $this->enrich_boat( PCIO_VIS_Boat_DB::get_boat( $id ) ), 200 );
	}

	public function delete_boat( WP_REST_Request $req ): WP_REST_Response {
		$id = (int) $req->get_param( 'id' );
		if ( ! PCIO_VIS_Boat_DB::get_boat( $id ) ) {
			return new WP_REST_Response( [ 'message' => __( 'Boat not found.', 'pcio-vis-boat' ) ], 404 );
		}
		PCIO_VIS_Boat_DB::delete_boat( $id );
		return new WP_REST_Response( [ 'deleted' => true ], 200 );
	}

	// ── Handlers: crew ────────────────────────────────────────────

	public function list_crew( WP_REST_Request $req ): WP_REST_Response {
		$boat_id = (int) $req->get_param( 'id' );
		return new WP_REST_Response(
			array_map( [ $this, 'enrich_crew_row' ], PCIO_VIS_Boat_DB::get_crew( $boat_id ) ),
			200
		);
	}

	public function add_crew( WP_REST_Request $req ): WP_REST_Response {
		$boat_id   = (int) $req->get_param( 'id' );
		$body      = (array) $req->get_json_params();
		$member_id = absint( $body['member_id'] ?? 0 );
		$sub_id    = absint( $body['subscription_id'] ?? 0 );

		if ( ! $member_id ) {
			return new WP_REST_Response( [ 'message' => __( 'A member ID is required.', 'pcio-vis-boat' ) ], 422 );
		}
		if ( ! PCIO_VIS_Boat_DB::get_boat( $boat_id ) ) {
			return new WP_REST_Response( [ 'message' => __( 'Boat not found.', 'pcio-vis-boat' ) ], 404 );
		}
		PCIO_VIS_Boat_DB::add_crew( $boat_id, $member_id, $sub_id );

		return new WP_REST_Response(
			array_map( [ $this, 'enrich_crew_row' ], PCIO_VIS_Boat_DB::get_crew( $boat_id ) ),
			200
		);
	}

	public function remove_crew( WP_REST_Request $req ): WP_REST_Response {
		PCIO_VIS_Boat_DB::remove_crew(
			(int) $req->get_param( 'id' ),
			(int) $req->get_param( 'mid' )
		);
		return new WP_REST_Response( [ 'removed' => true ], 200 );
	}

	// ── Handler: member self-service boat update ──────────────────

	public function update_my_boat( WP_REST_Request $req ): WP_REST_Response {
		$id   = (int) $req->get_param( 'id' );
		$body = (array) $req->get_json_params();
		unset( $body['owner_member_id'], $body['id'], $body['created'], $body['updated'] );
		if ( ! PCIO_VIS_Boat_DB::update_boat( $id, $body ) ) {
			return new WP_REST_Response(
				[ 'message' => __( 'Could not save boat. Please try again.', 'pcio-vis-boat' ) ],
				500
			);
		}
		return new WP_REST_Response( PCIO_VIS_Boat_DB::get_boat( $id ), 200 );
	}

	// ── Handler: member boats ─────────────────────────────────────

	public function member_boats( WP_REST_Request $req ): WP_REST_Response {
		$member_id = (int) $req->get_param( 'member_id' );
		$boats     = PCIO_VIS_Boat_DB::get_boats_for_member( $member_id );
		return new WP_REST_Response( array_map( [ $this, 'enrich_boat' ], $boats ), 200 );
	}

	// ── Enrichment ────────────────────────────────────────────────

	/**
	 * Add the owner's display name to a boat row for the API response.
	 *
	 * @param array<string,mixed>|null $boat
	 * @return array<string,mixed>
	 */
	private function enrich_boat( ?array $boat ): array {
		if ( ! $boat ) {
			return [];
		}
		$owner               = class_exists( 'PCIO_VIS_DB' ) ? PCIO_VIS_DB::get( (int) $boat['owner_member_id'] ) : null;
		$boat['owner_name']   = $owner ? (string) $owner['name'] : '';
		$boat['owner_number'] = $owner ? (string) $owner['member_number'] : '';
		return $boat;
	}

	/**
	 * Add member display name and subscription activity to a crew row.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function enrich_crew_row( array $row ): array {
		$member                = class_exists( 'PCIO_VIS_DB' ) ? PCIO_VIS_DB::get( $row['member_id'] ) : null;
		$row['member_name']    = $member ? (string) $member['name'] : '';
		$row['member_number']  = $member ? (string) $member['member_number'] : '';

		// Subscription activity — requires pcio-vis-products to be active.
		if ( $row['subscription_id'] > 0 && class_exists( 'PCIO_VIS_Products_DB' ) ) {
			$sub                       = PCIO_VIS_Products_DB::get_subscription( $row['subscription_id'] );
			$row['subscription_active'] = $sub
				&& ! empty( $sub['expire_date'] )
				&& strtotime( (string) $sub['expire_date'] ) >= strtotime( gmdate( 'Y-m-d' ) );
			$row['subscription_expires'] = $sub ? (string) $sub['expire_date'] : '';
		} else {
			$row['subscription_active']  = null; // no subscription linked
			$row['subscription_expires'] = '';
		}

		return $row;
	}
}
