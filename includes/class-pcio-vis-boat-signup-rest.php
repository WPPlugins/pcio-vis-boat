<?php
if ( ! defined( 'ABSPATH' ) ) {
exit;
}

/**
 * Kept for file-inclusion compatibility. Route replaced by core /member-signup endpoint
 * wired through PCIO_VIS_Boat_Signup_Hooks::initiate_payment.
 */
class PCIO_VIS_Boat_Signup_Rest {

public function register(): void {}
}
