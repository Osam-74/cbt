<?php

namespace EduCBTPro\Services;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Print designs ("templates") for the three printed documents: the report card, the transcript and the broadsheet.
 *
 * WHO CONTROLS IT. Only a WordPress administrator (the platform administrator who registers schools). A school's
 * principal and teachers never see a picker and never see the name of a design: a school simply prints with whatever the
 * administrator assigned, and it applies by itself whenever a document is printed. Every write goes through
 * set_for_school() and set_site_defaults(), and both refuse anyone without manage_options.
 *
 * HOW A DESIGN IS CHOSEN. For one school and one document: the school's own choice, else the site-wide default, else
 * "classic". "Classic" is the design every school printed before this existed, and it adds nothing to a document, so a
 * school with no choice prints exactly as it always did.
 *
 * The designs only change colour, type, borders, fills and the letterhead layout. They never touch column widths, the
 * density ladder, the watermark layers or the page-break rules: those exist because of real printing bugs.
 */
class DocumentTemplates {

    public const CLASSIC = 'classic';

    /** The three printed documents, and the school-row column that stores the choice for each. */
    public const KINDS = [
        'report'     => [ 'label' => 'Report card', 'column' => 'report_template' ],
        'transcript' => [ 'label' => 'Transcript',  'column' => 'transcript_template' ],
        'broadsheet' => [ 'label' => 'Broadsheet',  'column' => 'broadsheet_template' ],
    ];

    /**
     * Every design. The key is what is stored; it is also the suffix of the stylesheet class `educbt-tpl-<key>`.
     * A new design must be added here AND in includes/Services/DocumentTemplateCss.php.
     *
     * @return array<string,array{label:string,tagline:string,swatch:array<int,string>}>
     */
    public static function all(): array {
        return [
            'classic'  => [ 'label' => 'Classic',  'tagline' => 'The original sheet. Black rules, plain and traditional.',            'swatch' => [ '#111111', '#ffffff', '#cccccc' ] ],
            'heritage' => [ 'label' => 'Heritage', 'tagline' => 'Navy and gold, double ruled. A traditional grammar school.',         'swatch' => [ '#14213d', '#c9a227', '#f6efe0' ] ],
            'metro'    => [ 'label' => 'Metro',    'tagline' => 'Contemporary. Left-aligned letterhead and a teal accent bar.',        'swatch' => [ '#0f766e', '#f59e0b', '#ecfdf5' ] ],
            'ledger'   => [ 'label' => 'Ledger',   'tagline' => 'Monochrome, hairline rules, no fills. Photocopies cleanly.',          'swatch' => [ '#111111', '#777777', '#ffffff' ] ],
            'royal'    => [ 'label' => 'Royal',    'tagline' => 'Burgundy with a framed page border. A certificate feel.',             'swatch' => [ '#7a1e2c', '#b08d57', '#fbf1f2' ] ],
            'bright'   => [ 'label' => 'Bright',   'tagline' => 'Friendly and rounded, with colour. For nursery and primary.',         'swatch' => [ '#2563eb', '#f97316', '#dbeafe' ] ],
        ];
    }

    public static function is_valid( $key ): bool {
        return is_string( $key ) && isset( self::all()[ $key ] );
    }

    /** The design to use: the school's choice, else the site default, else classic. Anything unknown reads as "not set". */
    public static function resolve( $school_choice, $site_default ): string {
        if ( self::is_valid( $school_choice ) ) {
            return (string) $school_choice;
        }

        return self::is_valid( $site_default ) ? (string) $site_default : self::CLASSIC;
    }

    /** The class added to a document's root for a design. Classic adds nothing, so its output is unchanged. */
    public static function css_class( string $key ): string {
        return ( $key === self::CLASSIC || ! self::is_valid( $key ) ) ? '' : 'educbt-tpl-' . $key;
    }

    private static function option_name( string $kind ): string {
        return 'educbt_default_' . $kind . '_template';
    }

    /** @return array<string,string> kind => design key, for the whole site. */
    public static function site_defaults(): array {
        $out = [];
        foreach ( array_keys( self::KINDS ) as $kind ) {
            $out[ $kind ] = self::resolve( null, get_option( self::option_name( $kind ), self::CLASSIC ) );
        }

        return $out;
    }

    /**
     * What a school's three documents print with. Reads the school row each time, so a change by the administrator
     * applies to the very next document.
     *
     * @return array<string,string> kind => design key
     */
    public static function for_school( int $school_id ): array {
        global $wpdb;

        $defaults = self::site_defaults();
        $row      = $school_id > 0
            ? $wpdb->get_row(
                $wpdb->prepare( 'SELECT * FROM ' . $wpdb->prefix . 'educbt_schools WHERE id = %d', $school_id ),
                ARRAY_A
            )
            : null;

        $out = [];
        foreach ( self::KINDS as $kind => $meta ) {
            // A column that does not exist yet (the site is mid-update) reads as "not set": the document still prints.
            $out[ $kind ] = self::resolve( is_array( $row ) ? ( $row[ $meta['column'] ] ?? null ) : null, $defaults[ $kind ] );
        }

        return $out;
    }

    /** The design stored for the school itself, or null where it follows the site default. For the admin form only. */
    public static function stored_for_school( int $school_id ): array {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare( 'SELECT * FROM ' . $wpdb->prefix . 'educbt_schools WHERE id = %d', $school_id ),
            ARRAY_A
        );

        $out = [];
        foreach ( self::KINDS as $kind => $meta ) {
            $value        = is_array( $row ) ? ( $row[ $meta['column'] ] ?? null ) : null;
            $out[ $kind ] = self::is_valid( $value ) ? (string) $value : null;
        }

        return $out;
    }

    /**
     * Turns what a form posted into a clean choice per document. A kind that was not posted is left out (so it is not
     * changed). "" means "follow the site default" and is returned as null. An unknown key is an error.
     *
     * @param  array<string,mixed> $posted
     * @return array{values:array<string,?string>,error:string}
     */
    public static function clean( array $posted, bool $allow_inherit ): array {
        $values = [];

        foreach ( array_keys( self::KINDS ) as $kind ) {
            if ( ! array_key_exists( $kind, $posted ) ) {
                continue;
            }

            $value = is_string( $posted[ $kind ] ) ? trim( $posted[ $kind ] ) : '';

            if ( $value === '' ) {
                if ( ! $allow_inherit ) {
                    return [ 'values' => [], 'error' => 'Choose a design for the ' . strtolower( self::KINDS[ $kind ]['label'] ) . '.' ];
                }
                $values[ $kind ] = null;
                continue;
            }

            if ( ! self::is_valid( $value ) ) {
                return [ 'values' => [], 'error' => 'That design is not available.' ];
            }

            $values[ $kind ] = $value;
        }

        return [ 'values' => $values, 'error' => '' ];
    }

    /**
     * Assigns a school's designs. Administrators only. Returns an error message, or '' when saved.
     *
     * @param array<string,mixed> $posted kind => key ('' = follow the site default); a missing kind is left alone
     */
    public function set_for_school( int $school_id, array $posted ): string {
        global $wpdb;

        if ( ! current_user_can( 'manage_options' ) ) {
            return 'Only the platform administrator can change document designs.';
        }

        $clean = self::clean( $posted, true );
        if ( $clean['error'] !== '' ) {
            return $clean['error'];
        }

        $table = $wpdb->prefix . 'educbt_schools';
        if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id = %d", $school_id ) ) < 1 ) {
            return 'School not found.';
        }

        $before = self::stored_for_school( $school_id );

        foreach ( $clean['values'] as $kind => $value ) {
            $column = self::KINDS[ $kind ]['column'];
            // NULL is written as a real NULL: a prepared "%s" would store the text "".
            if ( $value === null ) {
                $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$column} = NULL WHERE id = %d", $school_id ) );
            } else {
                $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$column} = %s WHERE id = %d", $value, $school_id ) );
            }
        }

        do_action( 'educbt_document_templates_changed', $school_id, $before, self::stored_for_school( $school_id ), get_current_user_id() );

        return '';
    }

    /** Sets the site-wide default for each document. Administrators only. Returns an error message, or '' when saved. */
    public function set_site_defaults( array $posted ): string {
        if ( ! current_user_can( 'manage_options' ) ) {
            return 'Only the platform administrator can change document designs.';
        }

        $clean = self::clean( $posted, false );
        if ( $clean['error'] !== '' ) {
            return $clean['error'];
        }

        $before = self::site_defaults();
        foreach ( $clean['values'] as $kind => $value ) {
            update_option( self::option_name( $kind ), (string) $value, false );
        }

        do_action( 'educbt_document_templates_changed', 0, $before, self::site_defaults(), get_current_user_id() );

        return '';
    }
}
