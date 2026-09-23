<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Custom admin tables; caching would hide real-time changes. Schema changes are intentional install/uninstall routines.

/**
 * Database layer for PCIO VIS Boat.
 *
 * Tables (all prefixed with $wpdb->prefix)
 * ─────────────────────────────────────────
 *   me_boat_boats  – one row per physical boat. `owner_member_id` is the
 *                    registered owner (FK to the core members table). Stores
 *                    home harbour, name, type, model, build year, sail number
 *                    and MMSI number.
 *
 *   me_boat_crew   – zero-or-more additional members per boat. Each crew row
 *                    may optionally reference a pcio-vis-products subscription
 *                    (`subscription_id`) so that the crew member's activity
 *                    status can be checked against the subscription expiry.
 */
class PCIO_VIS_Boat_DB {

	const TABLE_BOATS = 'me_boat_boats';
	const TABLE_CREW  = 'me_boat_crew';
	const DB_VERSION  = '1.1.0';

	public static function t_boats(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_BOATS;
	}

	public static function t_crew(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_CREW;
	}

	// ── Schema ────────────────────────────────────────────────────

	/**
	 * Create tables on first install / version bump.
	 *
	 * Uses $wpdb->prepare with %i (WP 6.2+ table-identifier placeholder) so the
	 * table name is safely quoted without touching dbDelta (which cannot accept
	 * prepared SQL).
	 */
	public static function install(): void {
		if ( get_option( 'pcio_me_boat_db_version' ) === self::DB_VERSION ) {
			return;
		}

		global $wpdb;

		// Migration 1.0.0 → 1.1.0: add harbour_id column if the table already exists.
		$stored = (string) get_option( 'pcio_me_boat_db_version', '' );
		if ( '1.0.0' === $stored ) {
			$has_col = (int) $wpdb->get_var( $wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
				self::t_boats(),
				'harbour_id'
			) );
			if ( ! $has_col ) {
				$wpdb->query( $wpdb->prepare(
					'ALTER TABLE %i ADD COLUMN harbour_id INT NOT NULL DEFAULT 0 AFTER owner_member_id, ADD KEY idx_boat_harbour (harbour_id)',
					self::t_boats()
				) );
			}
		}

		$wpdb->query(
			$wpdb->prepare(
				"CREATE TABLE IF NOT EXISTS %i (
					id              INT          NOT NULL AUTO_INCREMENT,
					home_harbour    VARCHAR(200) NOT NULL DEFAULT '',
					boat_name       VARCHAR(200) NOT NULL DEFAULT '',
					boat_type       VARCHAR(100) NOT NULL DEFAULT '',
					boat_model      VARCHAR(100) NOT NULL DEFAULT '',
					build_year      SMALLINT              DEFAULT NULL,
					sail_id         VARCHAR(50)  NOT NULL DEFAULT '',
					mmsi            VARCHAR(20)  NOT NULL DEFAULT '',
					owner_member_id INT          NOT NULL DEFAULT 0,
					harbour_id      INT          NOT NULL DEFAULT 0,
					note            TEXT,
					created         DATETIME     DEFAULT CURRENT_TIMESTAMP,
					updated         DATETIME     DEFAULT CURRENT_TIMESTAMP,
					PRIMARY KEY (id),
					KEY idx_boat_owner (owner_member_id),
					KEY idx_boat_harbour (harbour_id)
				) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;",
				self::t_boats()
			)
		);

		$wpdb->query(
			$wpdb->prepare(
				"CREATE TABLE IF NOT EXISTS %i (
					id              INT NOT NULL AUTO_INCREMENT,
					boat_id         INT NOT NULL,
					member_id       INT NOT NULL,
					subscription_id INT NOT NULL DEFAULT 0,
					created         DATETIME DEFAULT CURRENT_TIMESTAMP,
					PRIMARY KEY  (id),
					UNIQUE KEY idx_crew_boat_member (boat_id, member_id),
					KEY idx_crew_member (member_id)
				) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;",
				self::t_crew()
			)
		);

		PCIO_VIS_Boat_Harbours_DB::install();
		PCIO_VIS_Boat_Harbours_DB::seed();

		update_option( 'pcio_me_boat_db_version', self::DB_VERSION );
	}

	/**
	 * Drop both tables. Used by uninstall.php.
	 */
	public static function drop_tables(): void {
		global $wpdb;
		// Drop crew first (references boats).
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::t_crew() ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::t_boats() ) );
	}

	// ── Boats ─────────────────────────────────────────────────────

	/**
	 * All boats, optionally filtered by owner, ordered by boat name.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_boats( int $owner_member_id = 0 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE ( %d = 0 OR owner_member_id = %d ) ORDER BY boat_name ASC',
				self::t_boats(),
				$owner_member_id,
				$owner_member_id
			),
			ARRAY_A
		);
		return array_map( [ self::class, 'shape_boat' ], $rows ?: [] );
	}

	public static function get_boat( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::t_boats(), $id ),
			ARRAY_A
		);
		return $row ? self::shape_boat( $row ) : null;
	}

	/**
	 * All boats where the given member is the registered owner OR a crew member.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_boats_for_member( int $member_id ): array {
		// Owned boats.
		$owned     = self::get_boats( $member_id );
		$owned_ids = array_column( $owned, 'id' );

		// Boats where this member appears in the crew table.
		global $wpdb;
		$crew_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT b.* FROM %i b INNER JOIN %i c ON c.boat_id = b.id WHERE c.member_id = %d ORDER BY b.boat_name ASC',
				self::t_boats(),
				self::t_crew(),
				$member_id
			),
			ARRAY_A
		);
		$crew_boats = array_map( [ self::class, 'shape_boat' ], $crew_rows ?: [] );

		// Merge, dedup by id.
		$all = $owned;
		foreach ( $crew_boats as $boat ) {
			if ( ! in_array( (int) $boat['id'], $owned_ids, true ) ) {
				$all[] = $boat;
			}
		}

		usort( $all, static fn( $a, $b ) => strcmp( $a['boat_name'], $b['boat_name'] ) );
		return $all;
	}

	/**
	 * Create a boat. Returns the new id, or false on failure.
	 *
	 * @return int|false
	 */
	public static function create_boat( int $owner_member_id, array $data ) {
		global $wpdb;
		$clean = self::sanitize_boat( $data );
		$clean['owner_member_id'] = $owner_member_id;
		$wpdb->insert( self::t_boats(), $clean, self::boat_formats( $clean ) );
		return $wpdb->insert_id ? (int) $wpdb->insert_id : false;
	}

	public static function update_boat( int $id, array $data ): bool {
		global $wpdb;
		$clean = self::sanitize_boat( $data );
		if ( ! $clean ) {
			return false;
		}
		$clean['updated'] = current_time( 'mysql' );
		return false !== $wpdb->update(
			self::t_boats(),
			$clean,
			[ 'id' => $id ],
			self::boat_formats( $clean ),
			[ '%d' ]
		);
	}

	/**
	 * Delete a boat and all its crew links.
	 */
	public static function delete_boat( int $id ): bool {
		global $wpdb;
		$wpdb->delete( self::t_crew(), [ 'boat_id' => $id ], [ '%d' ] );
		return false !== $wpdb->delete( self::t_boats(), [ 'id' => $id ], [ '%d' ] );
	}

	/**
	 * Delete all boats owned by a member and remove any crew associations for
	 * that member on other boats. Called when the core deletes a member.
	 */
	public static function delete_member_data( int $member_id ): void {
		foreach ( self::get_boats( $member_id ) as $boat ) {
			self::delete_boat( (int) $boat['id'] );
		}
		global $wpdb;
		$wpdb->delete( self::t_crew(), [ 'member_id' => $member_id ], [ '%d' ] );
	}

	// ── Crew ──────────────────────────────────────────────────────

	/**
	 * All crew rows for a boat, ordered by creation date.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_crew( int $boat_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE boat_id = %d ORDER BY id ASC',
				self::t_crew(),
				$boat_id
			),
			ARRAY_A
		);
		return array_map( [ self::class, 'shape_crew' ], $rows ?: [] );
	}

	/**
	 * Add a member to a boat's crew. Idempotent: returns the existing id if the
	 * link already exists.
	 */
	public static function add_crew( int $boat_id, int $member_id, int $subscription_id = 0 ): int {
		global $wpdb;
		$exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE boat_id = %d AND member_id = %d',
				self::t_crew(),
				$boat_id,
				$member_id
			)
		);
		if ( $exists ) {
			return $exists;
		}
		$wpdb->insert(
			self::t_crew(),
			[
				'boat_id'         => $boat_id,
				'member_id'       => $member_id,
				'subscription_id' => $subscription_id,
			],
			[ '%d', '%d', '%d' ]
		);
		return (int) $wpdb->insert_id;
	}

	public static function remove_crew( int $boat_id, int $member_id ): bool {
		global $wpdb;
		return false !== $wpdb->delete(
			self::t_crew(),
			[ 'boat_id' => $boat_id, 'member_id' => $member_id ],
			[ '%d', '%d' ]
		);
	}

	// ── Internal helpers ──────────────────────────────────────────

	/**
	 * @return array<string,mixed>
	 */
	private static function shape_boat( array $row ): array {
		return [
			'id'              => (int) $row['id'],
			'home_harbour'    => (string) $row['home_harbour'],
			'boat_name'       => (string) $row['boat_name'],
			'boat_type'       => (string) $row['boat_type'],
			'boat_model'      => (string) $row['boat_model'],
			'build_year'      => isset( $row['build_year'] ) && $row['build_year'] !== null
								? (int) $row['build_year']
								: null,
			'sail_id'         => (string) $row['sail_id'],
			'mmsi'            => (string) $row['mmsi'],
			'owner_member_id' => (int) $row['owner_member_id'],
			'harbour_id'      => (int) ( $row['harbour_id'] ?? 0 ),
			'note'            => (string) ( $row['note'] ?? '' ),
			'created'         => (string) $row['created'],
			'updated'         => (string) $row['updated'],
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function shape_crew( array $row ): array {
		return [
			'id'              => (int) $row['id'],
			'boat_id'         => (int) $row['boat_id'],
			'member_id'       => (int) $row['member_id'],
			'subscription_id' => (int) $row['subscription_id'],
			'created'         => (string) $row['created'],
		];
	}

	/**
	 * Sanitize an incoming boat data payload to writable fields only.
	 * `id`, `owner_member_id`, `created`, `updated` are excluded.
	 *
	 * @return array<string,mixed>
	 */
	private static function sanitize_boat( array $data ): array {
		$out = [];

		$varchar_fields = [
			'home_harbour' => 200,
			'boat_name'    => 200,
			'boat_type'    => 100,
			'boat_model'   => 100,
			'sail_id'      => 50,
			'mmsi'         => 20,
		];

		if ( array_key_exists( 'harbour_id', $data ) ) {
			$out['harbour_id'] = absint( $data['harbour_id'] );
		}

		foreach ( $varchar_fields as $key => $max_len ) {
			if ( array_key_exists( $key, $data ) ) {
				$out[ $key ] = substr( sanitize_text_field( (string) $data[ $key ] ), 0, $max_len );
			}
		}

		if ( array_key_exists( 'build_year', $data ) ) {
			$val              = $data['build_year'];
			$out['build_year'] = ( $val !== null && $val !== '' ) ? (int) $val : null;
		}

		if ( array_key_exists( 'note', $data ) ) {
			$out['note'] = sanitize_textarea_field( (string) $data['note'] );
		}

		return $out;
	}

	/**
	 * Return a format array (for $wpdb->insert / update) matching the given
	 * data keys.
	 *
	 * @return string[]
	 */
	private static function boat_formats( array $data ): array {
		$int_keys = [ 'id', 'owner_member_id', 'harbour_id', 'build_year' ];
		$formats  = [];
		foreach ( $data as $key => $value ) {
			if ( in_array( $key, $int_keys, true ) ) {
				$formats[] = ( $value === null ) ? '%s' : '%d';
			} else {
				$formats[] = '%s';
			}
		}
		return $formats;
	}
}
