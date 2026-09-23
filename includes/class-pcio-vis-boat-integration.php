<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Integration between PCIO VIS Boat and the core Member Event plugin.
 *
 * Wiring (all hooks live in the core, each degrades gracefully):
 *   pcio_me_all_caps / pcio_me_cap_labels         — vis_boat_manage in Roles matrix
 *   pcio_me_default_role_caps / pcio_me_sync_caps — default-cap sync
 *   pcio_me_member_fields                          — "Boat" column in member list
 *   pcio_me_member_row                             — populate boat name per row
 *   pcio_me_member_deleted                         — clean up boats on member delete
 *   pcio_me_home_cards                             — "Boats" tile on /vis/ landing
 *   pcio_me_nav_items                              — "Boats" nav link
 */
class PCIO_VIS_Boat_Integration {

	public function register(): void {
		add_filter( 'pcio_me_all_caps',          [ $this, 'register_caps' ] );
		add_filter( 'pcio_me_cap_labels',        [ $this, 'register_cap_labels' ] );
		add_filter( 'pcio_me_default_role_caps', [ $this, 'register_default_role_caps' ] );
		add_action( 'pcio_me_sync_caps',         [ $this, 'grant_native_role_caps' ] );

		add_filter( 'pcio_me_member_fields', [ $this, 'add_member_field' ] );
		add_filter( 'pcio_me_member_row',    [ $this, 'decorate_member_row' ] );
		add_action( 'pcio_me_member_deleted',[ $this, 'on_member_deleted' ] );
		add_filter( 'pcio_me_members_cell_html', [ $this, 'render_boat_cell' ], 10, 3 );

		add_action( 'pcio_me_home_cards',       [ $this, 'render_home_card' ] );
		add_filter( 'pcio_me_nav_items',        [ $this, 'add_nav_item' ], 10, 2 );
		add_action( 'pcio_me_shortcodes_after', [ $this, 'render_shortcodes_docs' ] );
		add_filter( 'pcio_me_profile_config',   [ $this, 'inject_profile_config' ] );
	}

	// ── Capabilities ──────────────────────────────────────────────

	/**
	 * @param string[] $caps
	 * @return string[]
	 */
	public function register_caps( array $caps ): array {
		return array_merge( $caps, array_keys( PCIO_VIS_Boat_Plugin::CAP_ROLE_MAP ) );
	}

	/**
	 * @param array<string,string> $labels
	 * @return array<string,string>
	 */
	public function register_cap_labels( array $labels ): array {
		$labels['vis_boat_manage'] = __( 'Manage boat register', 'pcio-vis-boat' );
		return $labels;
	}

	/**
	 * Grant vis_boat_manage to the "System Admin" Vis role by default, so the
	 * core "Sync capabilities" action picks it up on existing installs.
	 *
	 * @param array<string,string[]> $defaults  Map of vis-role slug → cap slugs.
	 * @return array<string,string[]>
	 */
	public function register_default_role_caps( array $defaults ): array {
		$slug              = 'system-admin';
		$defaults[ $slug ] = array_values( array_unique( array_merge(
			$defaults[ $slug ] ?? [],
			array_keys( PCIO_VIS_Boat_Plugin::CAP_ROLE_MAP )
		) ) );
		return $defaults;
	}

	/**
	 * Re-grant vis_boat_manage to its native WP roles when the core "Sync
	 * capabilities" action runs (mirrors plugin-activation behaviour).
	 */
	public function grant_native_role_caps(): void {
		foreach ( PCIO_VIS_Boat_Plugin::CAP_ROLE_MAP as $cap => $roles ) {
			foreach ( $roles as $role_slug ) {
				$role = get_role( $role_slug );
				if ( $role ) {
					$role->add_cap( $cap );
				}
			}
		}
	}

	// ── Member list ───────────────────────────────────────────────

	/**
	 * Add a read-only "Boat" column to the member list table.
	 * The value is populated by decorate_member_row() below.
	 *
	 * @param array<int,array<string,mixed>> $fields
	 * @return array<int,array<string,mixed>>
	 */
	public function add_member_field( array $fields ): array {
		$fields[] = [
			'key'            => 'boat_names',
			'label'          => __( 'Boat', 'pcio-vis-boat' ),
			'type'           => 'text',
			'sortable'       => false,
			'list_col'       => true,
			'profile_readonly' => true,
			'meta'           => true,
		];
		return $fields;
	}

	/**
	 * Merge the member's boat name(s) into each row before it is rendered.
	 *
	 * @param array<string,mixed> $member
	 * @return array<string,mixed>
	 */
	public function decorate_member_row( array $member ): array {
		$boats                  = PCIO_VIS_Boat_DB::get_boats_for_member( (int) $member['id'] );
		$member['boat_names']   = $boats
			? implode( ', ', array_column( $boats, 'boat_name' ) )
			: '';
		$member['boat_data']    = $boats;
		return $member;
	}

	/**
	 * Render boat names as a clickable button that opens a detail popup.
	 * Hooked into the pcio_me_members_cell_html filter in [pcio_me_members].
	 *
	 * @param string              $html   Default cell HTML.
	 * @param array<string,mixed> $member Member row.
	 * @param array<string,mixed> $field  Field definition.
	 * @return string
	 */
	public function render_boat_cell( string $html, array $member, array $field ): string {
		if ( $field['key'] !== 'boat_names' || empty( $member['boat_data'] ) ) {
			return $html;
		}
		$boats = array_values( (array) $member['boat_data'] );
		$names = esc_html( implode( ', ', array_column( $boats, 'boat_name' ) ) );
		$json  = esc_attr( (string) wp_json_encode( $boats ) );
		return '<button type="button" class="pcio-boat-trigger" data-boat="' . $json . '"'
			. ' style="background:none;border:none;padding:0;cursor:pointer;color:inherit;text-decoration:underline;text-underline-offset:2px;font-size:inherit">'
			. $names
			. '</button>';
	}

	/**
	 * Remove all boat data for a deleted member.
	 */
	public function on_member_deleted( int $member_id ): void {
		PCIO_VIS_Boat_DB::delete_member_data( $member_id );
	}

	// ── /vis/ landing page ────────────────────────────────────────

	/**
	 * Render a "Boats" tile on the /vis/ home page for admins.
	 */
	public function render_home_card(): void {
		if ( ! current_user_can( 'vis_boat_manage' ) ) {
			return;
		}
		$url = home_url( 'vis/boats/' );
		?>
		<a class="me-home-card" href="<?php echo esc_url( $url ); ?>">
			<div class="me-home-card-icon">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
				     stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
					<line x1="12" y1="2" x2="12" y2="20"/>
					<path d="M12 5 L19 16 H12"/>
					<path d="M12 9 L6 16 H12"/>
					<path d="M4 20 Q12 23.5 20 20"/>
				</svg>
			</div>
			<div class="me-home-card-body">
				<h2 class="me-home-card-title">
					<?php esc_html_e( 'Boats', 'pcio-vis-boat' ); ?>
				</h2>
				<p class="me-home-card-desc">
					<?php esc_html_e( 'Browse and manage the boat register.', 'pcio-vis-boat' ); ?>
				</p>
			</div>
			<div class="me-home-card-arrow">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
				     stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
					<path d="M5 12h14M12 5l7 7-7 7"/>
				</svg>
			</div>
		</a>
		<?php
	}

	/**
	 * Add a "Boats" entry to the Vis navigation for admins.
	 *
	 * @param array<int,array<string,mixed>> $items
	 * @param string                         $current_path
	 * @return array<int,array<string,mixed>>
	 */
	public function add_nav_item( array $items, ?string $current_path ): array {
		if ( ! current_user_can( 'vis_boat_manage' ) ) {
			return $items;
		}
		$items[] = [
			'label'  => __( 'Boats', 'pcio-vis-boat' ),
			'url'    => home_url( 'vis/boats/' ),
			'active' => str_contains( (string) $current_path, '/vis/boats' ),
		];
		return $items;
	}

	// ── Profile config injection ──────────────────────────────────

	/**
	 * Inject boat REST URLs and i18n into the edit-profile JS config.
	 * Only runs when this extension is active.
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,mixed>
	 */
	public function inject_profile_config( array $config ): array {
		if ( ! defined( 'PCIO_VIS_REST_NS' ) ) {
			return $config;
		}
		$config['boatRest']     = rest_url( PCIO_VIS_REST_NS . '/boat' );
		$config['harboursRest'] = rest_url( PCIO_VIS_REST_NS . '/boat/harbours' );
		$config['i18n'] = array_merge( $config['i18n'] ?? [], [
			'labelBoatName'  => __( 'Boat name',    'pcio-vis-boat' ),
			'labelBoatType'  => __( 'Type',         'pcio-vis-boat' ),
			'labelBoatModel' => __( 'Model',        'pcio-vis-boat' ),
			'labelBuilt'     => __( 'Built',        'pcio-vis-boat' ),
			'labelSailId'    => __( 'Sail no.',     'pcio-vis-boat' ),
			'labelMMSI'      => __( 'MMSI',         'pcio-vis-boat' ),
			'labelHarbour'   => __( 'Harbour',      'pcio-vis-boat' ),
			'labelNote'      => __( 'Note',         'pcio-vis-boat' ),
			'btnSaveBoat'    => __( 'Save boat',    'pcio-vis-boat' ),
			'toastBoatSaved' => __( 'Boat saved.',  'pcio-vis-boat' ),
			'errBoatSave'    => __( 'Save failed: ','pcio-vis-boat' ),
		] );
		return $config;
	}

	// ── Shortcode reference ───────────────────────────────────────

	public function render_shortcodes_docs(): void {
		?>
		<hr style="margin:32px 0">

		<h2><?php esc_html_e( '[pcio_boat_signup]', 'pcio-vis-boat' ); ?></h2>
		<p>
			<?php esc_html_e( 'Public sign-up form for new boat-club members. Collects personal details and boat information, then directs the applicant to a Stripe payment page for the club membership subscription. After successful payment the member and boat records are created automatically.', 'pcio-vis-boat' ); ?>
		</p>
		<p>
			<strong><?php esc_html_e( 'Requires:', 'pcio-vis-boat' ); ?></strong>
			<?php esc_html_e( 'Plugins pcio-vis-tickets and pcio-vis-products must be active. A product with', 'pcio-vis-boat' ); ?>
			<code class="pcio-sc-code">product_name = club-membership</code>
			<?php esc_html_e( 'must exist in the shop and be set to active.', 'pcio-vis-boat' ); ?>
		</p>

		<table class="pcio-sc-table wp-list-table widefat">
			<thead><tr>
				<th style="width:22%"><?php esc_html_e( 'Attribute', 'pcio-vis-boat' ); ?></th>
				<th style="width:12%"><?php esc_html_e( 'Type', 'pcio-vis-boat' ); ?></th>
				<th style="width:14%"><?php esc_html_e( 'Default', 'pcio-vis-boat' ); ?></th>
				<th><?php esc_html_e( 'Description', 'pcio-vis-boat' ); ?></th>
			</tr></thead>
			<tbody>
				<tr>
					<td><code class="pcio-sc-code">cancel_url</code></td>
					<td><?php esc_html_e( 'URL', 'pcio-vis-boat' ); ?></td>
					<td><code class="pcio-sc-code">/</code></td>
					<td><?php esc_html_e( 'Page the visitor is sent to if they cancel at the Stripe payment step. Defaults to the site home page.', 'pcio-vis-boat' ); ?></td>
				</tr>
			</tbody>
		</table>

		<strong><?php esc_html_e( 'Form fields collected', 'pcio-vis-boat' ); ?></strong>
		<ul style="list-style:disc;margin-left:24px;margin-top:8px">
			<li><strong><?php esc_html_e( 'Member details:', 'pcio-vis-boat' ); ?></strong>
				<?php esc_html_e( 'Full name (required), email (required), phone, address.', 'pcio-vis-boat' ); ?></li>
			<li><strong><?php esc_html_e( 'Boat details:', 'pcio-vis-boat' ); ?></strong>
				<?php esc_html_e( 'Boat name (required), home harbour, type, model, build year, sail number, MMSI (9 digits).', 'pcio-vis-boat' ); ?></li>
		</ul>

		<strong style="display:block;margin-top:16px"><?php esc_html_e( 'Examples', 'pcio-vis-boat' ); ?></strong>
		<code class="pcio-sc-block">[pcio_boat_signup]
[pcio_boat_signup cancel_url="/join/"]</code>
		<?php
	}
}
