<?php
/**
 * Plugin Name: Event Setup Sheet Viewer
 * Description: Displays the "setup" tab from a public Google Sheet on any WordPress page using the shortcode [event_setup_sheet].
 * Version: 1.1
 * Author: Winfield Little
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// ─── Admin Settings Page ───────────────────────────────────────────────────

add_action( 'admin_menu', 'essv_add_settings_page' );
function essv_add_settings_page() {
    add_options_page(
        'Event Setup Sheet Settings',
        'Event Setup Sheet',
        'manage_options',
        'event-setup-sheet',
        'essv_render_settings_page'
    );
}

add_action( 'admin_init', 'essv_register_settings' );
function essv_register_settings() {
    register_setting( 'essv_settings_group', 'essv_spreadsheet_id', 'sanitize_text_field' );
    register_setting( 'essv_settings_group', 'essv_api_key', 'sanitize_text_field' );
    register_setting( 'essv_settings_group', 'essv_sheet_name', 'sanitize_text_field' );
    register_setting( 'essv_settings_group', 'essv_cache_minutes', 'absint' );
}

function essv_render_settings_page() {
    ?>
    <div class="wrap">
        <h1>Event Setup Sheet Settings</h1>
        <p>Use the shortcode <code>[event_setup_sheet]</code> on any page to display your Google Sheet data.</p>

        <form method="post" action="options.php">
            <?php settings_fields( 'essv_settings_group' ); ?>
            <table class="form-table">
                <tr>
                    <th><label for="essv_spreadsheet_id">Spreadsheet ID</label></th>
                    <td>
                        <input type="text" id="essv_spreadsheet_id" name="essv_spreadsheet_id"
                               value="<?php echo esc_attr( get_option( 'essv_spreadsheet_id' ) ); ?>"
                               class="regular-text" />
                        <p class="description">
                            Found in your Google Sheet URL:<br>
                            <code>docs.google.com/spreadsheets/d/<strong>PASTE_THIS_PART</strong>/edit</code>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th><label for="essv_sheet_name">Sheet Tab Name</label></th>
                    <td>
                        <input type="text" id="essv_sheet_name" name="essv_sheet_name"
                               value="<?php echo esc_attr( get_option( 'essv_sheet_name', 'setup' ) ); ?>"
                               class="regular-text" />
                        <p class="description">The exact name of the tab you want to display (e.g. <strong>setup</strong>).</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="essv_api_key">Google API Key</label></th>
                    <td>
                        <input type="text" id="essv_api_key" name="essv_api_key"
                               value="<?php echo esc_attr( get_option( 'essv_api_key' ) ); ?>"
                               class="regular-text" />
                        <p class="description">
                            Get a free API key from <a href="https://console.cloud.google.com/" target="_blank">Google Cloud Console</a>
                            with the Google Sheets API enabled. See setup instructions below.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th><label for="essv_cache_minutes">Cache Duration (minutes)</label></th>
                    <td>
                        <input type="number" id="essv_cache_minutes" name="essv_cache_minutes"
                               value="<?php echo esc_attr( get_option( 'essv_cache_minutes', 10 ) ); ?>"
                               class="small-text" min="1" />
                        <p class="description">How often to pull fresh data from Google. 10 minutes is a good default.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button(); ?>
        </form>

        <?php
        // Test connection
        if ( isset( $_GET['essv_test'] ) && current_user_can( 'manage_options' ) ) {
            delete_transient( 'essv_sheet_data' );
            $result = essv_fetch_sheet_data();
            if ( is_wp_error( $result ) ) {
                echo '<div class="notice notice-error"><p><strong>Connection failed:</strong> ' . esc_html( $result->get_error_message() ) . '</p></div>';
            } else {
                echo '<div class="notice notice-success"><p><strong>Connection successful!</strong> Found ' . count( $result ) . ' row(s) of data.</p></div>';
            }
        }

        // Clear cache
        if ( isset( $_GET['essv_clear_cache'] ) && current_user_can( 'manage_options' ) ) {
            delete_transient( 'essv_sheet_data' );
            echo '<div class="notice notice-success"><p>Cache cleared.</p></div>';
        }
        ?>

        <p>
            <a href="<?php echo esc_url( add_query_arg( 'essv_test', '1' ) ); ?>" class="button">Test Connection</a>
            &nbsp;
            <a href="<?php echo esc_url( add_query_arg( 'essv_clear_cache', '1' ) ); ?>" class="button">Clear Cache</a>
        </p>

        <hr>
        <h2>Setup Instructions</h2>
        <ol>
            <li>Open your Google Sheet and go to <strong>File → Share → Share with others</strong>. Set it to <strong>"Anyone with the link can view"</strong>.</li>
            <li>Copy the Spreadsheet ID from the URL (the long string between <code>/d/</code> and <code>/edit</code>) and paste it above.</li>
            <li>Go to <a href="https://console.cloud.google.com/" target="_blank">console.cloud.google.com</a> and create a project (or use an existing one).</li>
            <li>Search for <strong>Google Sheets API</strong> and enable it.</li>
            <li>Go to <strong>APIs & Services → Credentials → Create Credentials → API Key</strong>.</li>
            <li>Copy the API key and paste it into the field above.</li>
            <li>Save your settings, then click <strong>Test Connection</strong> to confirm everything is working.</li>
            <li>Add the shortcode <code>[event_setup_sheet]</code> to any WordPress page.</li>
        </ol>
    </div>
    <?php
}

// ─── Fetch Sheet Data ──────────────────────────────────────────────────────

function essv_fetch_sheet_data() {
    $cache_minutes  = absint( get_option( 'essv_cache_minutes', 10 ) );
    $cached = get_transient( 'essv_sheet_data' );
    if ( $cached !== false ) return $cached;

    $spreadsheet_id = trim( get_option( 'essv_spreadsheet_id' ) );
    $api_key        = trim( get_option( 'essv_api_key' ) );
    $sheet_name     = trim( get_option( 'essv_sheet_name', 'setup' ) );

    if ( empty( $spreadsheet_id ) ) {
        return new WP_Error( 'no_id', 'No Spreadsheet ID set. Go to Settings → Event Setup Sheet.' );
    }
    if ( empty( $api_key ) ) {
        return new WP_Error( 'no_key', 'No API Key set. Go to Settings → Event Setup Sheet.' );
    }

    $range    = urlencode( $sheet_name );
    $url      = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheet_id}/values/{$range}?key={$api_key}";
    $response = wp_remote_get( $url, [ 'timeout' => 15 ] );

    if ( is_wp_error( $response ) ) return $response;

    $status = wp_remote_retrieve_response_code( $response );
    $body   = json_decode( wp_remote_retrieve_body( $response ), true );

    if ( $status !== 200 ) {
        $msg = isset( $body['error']['message'] ) ? $body['error']['message'] : 'API error (HTTP ' . $status . ').';
        return new WP_Error( 'api_error', $msg );
    }

    $values = isset( $body['values'] ) ? $body['values'] : [];
    set_transient( 'essv_sheet_data', $values, $cache_minutes * 60 );
    return $values;
}

// ─── Format Cell Values ────────────────────────────────────────────────────

function essv_format_cell( $value ) {
    $value = trim( $value );
    // Fix Google Sheets time-only values that show as "12/30/1899 HH:MM:SS"
    if ( preg_match( '/1899.+?(\d{1,2}):(\d{2})/i', $value, $m ) ) {
        $hour   = (int) $m[1];
        $minute = $m[2];
        $ampm   = $hour >= 12 ? 'PM' : 'AM';
        $hour12 = $hour % 12 === 0 ? 12 : $hour % 12;
        return $hour12 . ':' . $minute . ' ' . $ampm;
    }
    return $value;
}

// ─── Shortcode ─────────────────────────────────────────────────────────────

add_shortcode( 'event_setup_sheet', 'essv_render_shortcode' );
function essv_render_shortcode() {
    $data = essv_fetch_sheet_data();

    if ( is_wp_error( $data ) ) {
        if ( current_user_can( 'manage_options' ) ) {
            return '<p style="color:red;"><strong>Sheet Error (visible to admins only):</strong> ' . esc_html( $data->get_error_message() ) . '</p>';
        }
        return '<p>Unable to load sheet data. Please check back later.</p>';
    }

    if ( empty( $data ) ) {
        return '<p>No data found in the sheet.</p>';
    }

    $headers    = array_shift( $data );
    $sheet_name = get_option( 'essv_sheet_name', 'setup' );
    $col_count  = count( $headers );

    ob_start();
    ?>
    <style>
        /* ── Shared ── */
        .essv-wrap { font-family: Arial, sans-serif; }
        .essv-title { font-size: 1.4em; font-weight: bold; margin-bottom: 14px; color: #333; text-transform: capitalize; }
        .essv-updated { font-size: 0.8em; color: #999; margin-top: 10px; }

        /* ── Desktop: scrollable table ── */
        .essv-outer { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .essv-table { width: 100%; border-collapse: collapse; font-size: 0.95em; min-width: 600px; }
        .essv-table th { background: #4a7c59; color: #fff; padding: 10px 14px; text-align: left; white-space: nowrap; }
        .essv-table td { padding: 9px 14px; border-bottom: 1px solid #e0e0e0; vertical-align: top; white-space: nowrap; }
        .essv-table tr:nth-child(even) td { background: #f7f9f7; }
        .essv-table tr:hover td { background: #eef4f0; }

        /* ── Mobile: card list ── */
        .essv-cards { display: none; }
        .essv-card { background: #fff; border: 1px solid #ddd; border-radius: 8px; padding: 14px 16px; margin-bottom: 14px; box-shadow: 0 1px 4px rgba(0,0,0,0.06); }
        .essv-card-row { display: flex; padding: 6px 0; border-bottom: 1px solid #f0f0f0; font-size: 0.93em; }
        .essv-card-row:last-child { border-bottom: none; }
        .essv-card-label { font-weight: bold; color: #4a7c59; min-width: 40%; max-width: 40%; padding-right: 10px; }
        .essv-card-value { color: #333; flex: 1; word-break: break-word; }

        @media (max-width: 700px) {
            .essv-outer  { display: none; }
            .essv-cards  { display: block; }
        }
    </style>
    <div class="essv-wrap">
        <div class="essv-title"><?php echo esc_html( ucfirst( $sheet_name ) ); ?></div>

        <?php if ( empty( $data ) ) : ?>
            <p>No data rows found.</p>
        <?php else : ?>

            <!-- Desktop table -->
            <div class="essv-outer">
                <table class="essv-table">
                    <thead>
                        <tr>
                            <?php foreach ( $headers as $header ) : ?>
                                <th><?php echo esc_html( $header ); ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $data as $row ) : ?>
                            <tr>
                                <?php
                                $row = array_pad( $row, $col_count, '' );
                                foreach ( $row as $cell ) :
                                ?>
                                    <td><?php echo nl2br( esc_html( essv_format_cell( $cell ) ) ); ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Mobile cards -->
            <div class="essv-cards">
                <?php foreach ( $data as $row ) : ?>
                    <?php $row = array_pad( $row, $col_count, '' ); ?>
                    <div class="essv-card">
                        <?php foreach ( $headers as $i => $header ) : ?>
                            <?php $cell_value = essv_format_cell( $row[ $i ] ); ?>
                            <?php if ( $cell_value !== '' ) : ?>
                                <div class="essv-card-row">
                                    <div class="essv-card-label"><?php echo esc_html( $header ); ?></div>
                                    <div class="essv-card-value"><?php echo nl2br( esc_html( $cell_value ) ); ?></div>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>

        <?php endif; ?>

        <p class="essv-updated">Last refreshed: <?php echo esc_html( current_time( 'F j, Y g:i a' ) ); ?></p>
    </div>
    <?php
    return ob_get_clean();
}