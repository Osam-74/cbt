<?php
/**
 * The base configuration for WordPress
 *
 * The wp-config.php creation script uses this file during the installation.
 * You don't have to use the web site, you can copy this file to "wp-config.php"
 * and fill in the values.
 *
 * This file contains the following configurations:
 *
 * * Database settings
 * * Secret keys
 * * Database table prefix
 * * Localized language
 * * ABSPATH
 *
 * @link https://wordpress.org/support/article/editing-wp-config-php/
 *
 * @package WordPress
 */

// ** Database settings - You can get this info from your web host ** //
/** The name of the database for WordPress */
define( 'DB_NAME', 'wp_test' );

/** Database username */
define( 'DB_USER', 'wp' );

/** Database password */
define( 'DB_PASSWORD', 'wp' );

/** Database hostname */
define( 'DB_HOST', '127.0.0.1' );

/** Database charset to use in creating database tables. */
define( 'DB_CHARSET', 'utf8' );

/** The database collate type. Don't change this if in doubt. */
define( 'DB_COLLATE', '' );

/**#@+
 * Authentication unique keys and salts.
 *
 * Change these to different unique phrases! You can generate these using
 * the {@link https://api.wordpress.org/secret-key/1.1/salt/ WordPress.org secret-key service}.
 *
 * You can change these at any point in time to invalidate all existing cookies.
 * This will force all users to have to log in again.
 *
 * @since 2.6.0
 */
define( 'AUTH_KEY',          'vF3,Tk+`/DJ4mv!Uk|>#q{uqfi@7M=Lf5AYeM.(JxY6Yvmc)Cu8|w:Pq,(jdnCto' );
define( 'SECURE_AUTH_KEY',   'NpI?5&fB8X^~|J;a<:g!rQ?TSk.~D*XPIA+u^8h|hb1#ms#+EyV,a? H[ZIr1j,>' );
define( 'LOGGED_IN_KEY',     '[-9LFN{c/7Ltb[:~mtYJRED:%2oDO}eekHuHnicf:J/W[NPN~lLCUQ*zT;RF=+N|' );
define( 'NONCE_KEY',         'Ef;FWcc1X9+J [X8L#:la@H]m?hLRvF<}9Sk{r_MC8~u0]7RXkK?pVq8e?u/(N!N' );
define( 'AUTH_SALT',         'LV0O KEyt .>` t2{Y9}6Co[O.+Iar)X@.Mz8L0_=jTN?!XS2G:ZC}Kbl=J_[OF&' );
define( 'SECURE_AUTH_SALT',  ',E?&hQmcTp8E!^|WO.yvd[&f51$XFw@&(.ve^a[A=R)s!>v$PSNUYI&<HKHB*eq0' );
define( 'LOGGED_IN_SALT',    'u#5%~/::6:O7VJu+Es^SDhh&2zGP?x&+)Q(j5G/Bm|.d,4cnVC.g?oLzRYRQ7`+o' );
define( 'NONCE_SALT',        'x5ac1,kO8E0qN`(FJ;2UCI.|inAe<omG>%-vYB3b;.6py(=T[A$rr0Wn{GZ[tap;' );
define( 'WP_CACHE_KEY_SALT', 'sb}a!..`A/? hh!fD7vA|m&e(J`%c7b#C:`}H;eLCNZxJ*)]aj>nNEuH=$CDi4Y_' );


/**#@-*/

/**
 * WordPress database table prefix.
 *
 * You can have multiple installations in one database if you give each
 * a unique prefix. Only numbers, letters, and underscores please!
 */
$table_prefix = 'wp_';


/* Add any custom values between this line and the "stop editing" line. */



/**
 * For developers: WordPress debugging mode.
 *
 * Change this to true to enable the display of notices during development.
 * It is strongly recommended that plugin and theme developers use WP_DEBUG
 * in their development environments.
 *
 * For information on other constants that can be used for debugging,
 * visit the documentation.
 *
 * @link https://wordpress.org/support/article/debugging-in-wordpress/
 */
if ( ! defined( 'WP_DEBUG' ) ) {
	define( 'WP_DEBUG', false );
}

/* That's all, stop editing! Happy publishing. */

/** Absolute path to the WordPress directory. */
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

/** Sets up WordPress vars and included files. */
require_once ABSPATH . 'wp-settings.php';
