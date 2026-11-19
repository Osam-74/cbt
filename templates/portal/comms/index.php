<?php
/**
 * Communications → Notifications.
 *
 * The inbox already exists (the bell in the top bar opens it under the account area). This is the same page
 * reached from the Communications menu, so there is ONE implementation of notifications and the two can never
 * drift apart. Its forms post back to the current address, so they work from either place.
 *
 * @var array<string,mixed> $educbt
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require EDUCBT_PRO_PATH . 'templates/portal/account/notifications.php';
