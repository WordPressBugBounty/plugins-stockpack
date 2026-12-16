<?php


if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
if ( ! class_exists( 'StockpackQuery' ) ) {
    class StockpackQuery {
        /**
         * @var Singleton The reference the *Singleton* instance of this class
         */
        private static $instance;

        /**
         * Api url
         */
        private $url = 'https://api.stockpack.co/api';
        /**
         * Api version
         */
        const VERSION = 'v1';

        public $admin;

        public $settings;

        public static function get_instance() {
            if ( null === self::$instance ) {
                self::$instance = new self();
            }

            return self::$instance;
        }

        /**
         * StockPack constructor.
         */
        protected function __construct() {
            if ( ! defined( 'STOCKPACK_URL' ) ) {
                $this->url = 'https://api.stockpack.co/api';
            } else {
                $this->url = STOCKPACK_URL;
            }

            add_action( 'init', array( $this, 'init' ) );
        }

        /**
         *
         */
        public function init() {
            $this->admin = \StockpackAdmin::get_instance();
            $this->settings = \StockpackSettings::get_instance();
            $this->actions();
            $this->filters();
        }

        /**
         *
         */
        public function filters() {

        }

        /**
         *
         */
        public function actions() {
            add_action( 'wp_ajax_query-stockpack', array( $this, 'query' ) ); // executed when logged in
            add_action( 'wp_ajax_license_cost-stockpack', array(
                $this,
                'license_cost'
            ) ); // executed when logged in
            add_action( 'wp_ajax_download-stockpack', array( $this, 'download' ) ); // executed when logged in
            add_action( 'wp_ajax_generate-stockpack', array( $this, 'generate' ) ); // executed when logged in
            add_action( 'wp_ajax_generate_status-stockpack', array(
                $this,
                'generate_status'
            ) ); // executed when logged in
            add_action( 'wp_ajax_cache-stockpack', array( $this, 'cache' ) ); // executed when logged in
            add_action( 'wp_ajax_validate-stockpack', array( $this, 'validate' ) ); // executed when logged in
            add_action( 'wp_ajax_terms-stockpack', array( $this, 'terms' ) ); // executed when logged in
            add_action( 'wp_ajax_token-stockpack', array( $this, 'token' ) ); // executed when logged in
            add_action( 'add_option_stockpack_basics', array( $this, 'forget_ai_prices' ) );
            add_action( 'update_option_stockpack_basics', array( $this, 'forget_ai_prices' ) );

            if($this->settings->get_url_debugging_setting() ==='yes') {
                add_action('http_api_debug', array($this, 'debug_wp_remote_post_and_get_request'), 10, 5);
            }
        }

        public function terms() {
            check_ajax_referer( 'stockpack_terms', 'security' );
            if ( ! current_user_can( 'upload_files' ) ) {
                wp_send_json_error();
            }

            $provider = '';
            if ( isset( $_REQUEST['provider'] ) ) {
                $provider = sanitize_key( $_REQUEST['provider'] );
            }

            wp_send_json_success( update_option( 'terms_accepted_' . $provider, true ) );
        }

        public function license_cost() {
            check_ajax_referer( 'stockpack_license_cost', 'security' );
            if ( ! current_user_can( 'upload_files' ) ) {
                wp_send_json_error();
            }
            $media_id = '';
            if ( isset( $_REQUEST['media_id'] ) ) {
                $media_id = sanitize_text_field( $_REQUEST['media_id'] );
            }

            $provider = 0;
            if ( isset( $_REQUEST['provider'] ) ) {
                $provider = sanitize_text_field( $_REQUEST['provider'] );
            }

            $response = $this->get_license_cost( $media_id, $provider );

            if ( isset( $response->data->error ) ) {
                wp_send_json_error( $this->handle_license_errors( $response->data ) );
                die();
            }

            if ( is_wp_error( $response ) ) {
                wp_send_json_error( $this->handle_license_errors( $response ) );
                die();
            }

            if ( $response->data->cost == - 1 ) {
                $response->data->cost_message = __( 'You already own the asset, you can proceed without additional cost', 'stockpack' );
            }

            if ( $response->data->cost == 1 && ! $response->data->cost_message ) {
                $response->data->cost_message = __( 'You will be charged for one image on you provider account', 'stockpack' );
            }

            if ( $this->already_in_library( $media_id ) ) {
                $no_free_download = isset( $_REQUEST['no_free_download'] ) && '1' === sanitize_text_field( $_REQUEST['no_free_download'] );
                $response->data->cost_message = $no_free_download
                    ? __( 'This image is already in your library. Adding it again reuses the file you downloaded before, so it will not use another download.', 'stockpack' )
                    : trim( __( 'This image is already in your library. Licensing it downloads the licensed file again and adds it as a new media item.', 'stockpack' ) . ' ' . $response->data->cost_message );
            }

            wp_send_json_success( $response->data, true );
        }

        private function already_in_library( $media_id ) {
            if ( ! $media_id ) {
                return false;
            }

            $query = new WP_Query( array(
                'post_type'      => 'attachment',
                'post_status'    => 'inherit',
                'fields'         => 'ids',
                'posts_per_page' => 1,
                'meta_query'     => array(
                    array(
                        'key'   => 'stockpack_id',
                        'value' => $media_id
                    )
                )
            ) );

            return $query->have_posts();
        }

        public function token() {
            $stockpack = StockPack::get_instance();
            check_ajax_referer( 'stockpack_token', 'security' );
            if ( ! current_user_can( $stockpack->admin->settings_capability() ) ) {
                wp_send_json_error();
            }
            $token = '';
            if ( isset( $_REQUEST['token'] ) ) {
                $token = sanitize_text_field( $_REQUEST['token'] );
            }
            wp_send_json_success( $stockpack->admin->set_api_key( $token ), true );
        }

        /**
         *
         */
        public function validate() {
            check_ajax_referer( 'stockpack_validate', 'security' );
            if ( ! current_user_can( StockPack::get_instance()->admin->settings_capability() ) ) {
                wp_send_json_error();
            }
            $key = '';
            if ( isset( $_REQUEST['key'] ) ) {
                $key = sanitize_key( $_REQUEST['key'] );
            }
            wp_send_json_success( $this->call( 'GET', 'validate/token', array( 'key' => $key ) ) );
        }

        /**
         *
         */
        public function query() {
            check_ajax_referer( 'stockpack_query', 'security' );
            if ( ! current_user_can( 'upload_files' ) ) {
                wp_send_json_error();
            }
            $query = array();
            if ( isset( $_REQUEST['query'] ) ) {
                $query = array_map( 'sanitize_text_field', wp_unslash( $_REQUEST['query'] ) );
            }

            if ( ! isset( $query['query'] ) ) {
                return wp_send_json_success( array() );
            }

            $images = $this->images( $query );
            if ( is_wp_error( $images ) ) {
                /** @var WP_Error $images */
                wp_send_json_error( $images );
                die();
            }

            if ( isset( $images->data->error ) ) {
                wp_send_json_error( $this->handle_search_errors( $images->data ) );
                die();
            }

            wp_send_json_success( $this->format( $images->data ) );
        }

        public function generate() {
            check_ajax_referer( 'stockpack_generate', 'security' );
            if ( ! current_user_can( 'upload_files' ) ) {
                wp_send_json_error( array( 'message' => __( 'You are not allowed to upload files', 'stockpack' ) ) );
            }

            /** @var StockPack $stockpack */
            $stockpack = StockPack::get_instance();
            if ( ! $stockpack->settings->get_api_key() ) {
                wp_send_json_error( array(
                    'message' => __( 'Add your StockPack API key in the plugin settings before generating images.',
                        'stockpack' )
                ) );
            }

            $args = array(
                'action' => $this->request_value( 'generate_action', 'generate' ),
            );

            if ( 'upscale' === $args['action'] ) {
                $args['image_url']    = esc_url_raw( $this->request_value( 'image_url' ) );
                $args['scale_factor'] = (int) $this->request_value( 'scale_factor', 2 );

                if ( ! $args['image_url'] ) {
                    wp_send_json_error( array( 'message' => __( 'Pick an image to upscale.', 'stockpack' ) ) );
                }
            } else {
                $args['prompt']     = $this->request_value( 'prompt' );
                $args['model']      = $this->request_value( 'model', 'mystic-25' );
                $args['resolution'] = $this->request_value( 'resolution', '2k' );

                $refine = esc_url_raw( $this->request_value( 'refine_url' ) );

                if ( $refine ) {
                    $args['refine_url'] = $refine;
                }

                if ( ! $args['prompt'] ) {
                    wp_send_json_error( array( 'message' => __( 'Describe the image you want first.', 'stockpack' ) ) );
                }
            }

            $response = $this->call( 'POST', 'generate', $args );

            if ( is_wp_error( $response ) ) {
                wp_send_json_error( $this->error_payload( $response ) );
            }

            if ( isset( $response->error ) ) {
                wp_send_json_error( $this->handle_search_errors( $response ) );
            }

            wp_send_json_success( $this->with_wallet( $response->data ) );
        }

        public function generate_status() {
            check_ajax_referer( 'stockpack_generate', 'security' );
            if ( ! current_user_can( 'upload_files' ) ) {
                wp_send_json_error( array( 'message' => __( 'You are not allowed to upload files', 'stockpack' ) ) );
            }

            $task = $this->request_value( 'task' );
            if ( ! $task ) {
                wp_send_json_error( array( 'message' => __( 'Unknown generation task.', 'stockpack' ) ) );
            }

            $response = $this->call( 'GET', 'generate/' . rawurlencode( $task ) );

            if ( is_wp_error( $response ) ) {
                wp_send_json_error( $this->error_payload( $response ) );
            }

            if ( isset( $response->error ) ) {
                wp_send_json_error( $this->handle_search_errors( $response ) );
            }

            if ( isset( $response->data->status ) && 'pending' === $response->data->status ) {
                wp_send_json_success( $response->data );
            }

            wp_send_json_success( $this->with_wallet( $response->data ) );
        }

        private function request_value( $key, $default = '' ) {
            if ( ! isset( $_REQUEST[ $key ] ) ) {
                return $default;
            }

            return sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) );
        }

        /**
         *
         */
        public function cache() {
            check_ajax_referer( 'stockpack_cache', 'security' );

            if ( ! current_user_can( 'upload_files' ) ) {
                wp_send_json_error();
            }
            $id = 0;

            if ( isset( $_REQUEST['media_id'] ) ) {
                $id = sanitize_text_field( $_REQUEST['media_id'] );
            }
            $args = array(
                'post_type'   => 'attachment',
                'post_status' => 'inherit',
                'meta_query'  => array(
                    array(
                        'key'   => 'stockpack_id',
                        'value' => $id
                    )
                )
            );
            $query = new WP_Query( $args );
            if ( ! $query->have_posts() ) {
                wp_send_json_error( array( 'message' => __( 'Image not found in cache', 'stockpack' ) ) );
            }

            wp_send_json_success( wp_prepare_attachment_for_js( $query->post->ID ) );

        }

        /**
         *
         */
        public function download() {
            check_ajax_referer( 'stockpack_download', 'security' );
            if ( ! current_user_can( 'upload_files' ) ) {
                wp_send_json_error( array( 'message' => __( 'You are not allowed to upload files', 'stockpack' ) ) );
            }

            $id = 0;
            if ( isset( $_REQUEST['media_id'] ) ) {
                $id = sanitize_text_field( $_REQUEST['media_id'] );
            }
            $post_id = 0;
            if ( isset( $_REQUEST['post_id'] ) ) {
                $post_id = sanitize_text_field( $_REQUEST['post_id'] );
            }
            $provider = 0;
            if ( isset( $_REQUEST['provider'] ) ) {
                $provider = sanitize_text_field( $_REQUEST['provider'] );
            }
            $must_license = false;
            if ( isset( $_REQUEST['must_license'] ) ) {
                $must_license = sanitize_text_field( $_REQUEST['must_license'] );
            }
            $new_filename = "";
            if ( isset( $_REQUEST['new_filename'] ) ) {
                $new_filename = sanitize_text_field( $_REQUEST['new_filename'] );
            }
            $search = isset( $_REQUEST['search_key'] ) ? sanitize_title( $_REQUEST['search_key'] ) : $this->get_domain();
            $description = isset( $_REQUEST['description'] ) ? sanitize_textarea_field( $_REQUEST['description'] ) : '';



            $image = $this->image( $id, $post_id, $description, $search, $must_license, $provider, $new_filename );

            if ( is_wp_error( $image ) ) {
                if ( strpos( $image->get_error_code(), 'limit_reached' ) !== false ) {
                    wp_send_json_error( $image );
                    die();
                }
                wp_send_json_error( array( 'message' => $image->get_error_message() ) );
            }

            wp_send_json_success( wp_prepare_attachment_for_js( $image ) );

        }



        public function is_provider_premium( $provider ) {
            return in_array( $provider, array(
                    'adobe_stock',
                    'getty',
                    'istock',
                    'deposit_photos'
                )
            );
        }

        public function images( $query = [] ) {
            if ( empty( $query['provider'] ) ) {
                $available = $this->settings->get_available_search_provider_slugs();
                if ( $available ) {
                    $query['available_providers'] = implode( ',', $available );
                }
            }

            return $this->call( 'GET', 'images/search', $query );
        }


        /**
         * @param $data
         *
         * @return array
         */
        private function format( $data ) {
            return $data;
        }


        public function get_license_cost( $media_id, $provider ) {

            return $this->call( 'GET', 'images/license-cost', array(
                'id'       => $media_id,
                'locale'   => get_locale(),
                'provider' => $provider
            ) );

        }

        public function get_ai_prices() {
            $cached = get_transient( 'stockpack_ai_prices' );

            if ( is_array( $cached ) ) {
                return $cached;
            }

            return $this->fetch_ai_prices();
        }

        public function get_ai_wallet( $fresh = false ) {
            $cached = get_transient( 'stockpack_ai_wallet' );

            if ( is_array( $cached ) && ! $fresh ) {
                return $cached;
            }

            $prices = $this->fetch_ai_prices();

            if ( ! $prices && is_array( $cached ) ) {
                return $cached;
            }

            return $this->wallet_from( $prices );
        }

        public function dashboard_url( $path = '' ) {
            $base = defined( 'STOCKPACK_DASHBOARD_URL' ) ? STOCKPACK_DASHBOARD_URL : 'https://stockpack.co';

            return rtrim( $base, '/' ) . ( $path ? '/' . ltrim( $path, '/' ) : '' );
        }

        private function fetch_ai_prices() {
            $prices = $this->request_ai_prices();

            if ( $prices ) {
                set_transient( 'stockpack_ai_prices', $prices, DAY_IN_SECONDS );
                set_transient( 'stockpack_ai_wallet', $this->wallet_from( $prices ), MINUTE_IN_SECONDS );

                return $prices;
            }

            $this->remember_failure( 'stockpack_ai_prices', array() );
            $this->remember_failure( 'stockpack_ai_wallet', $this->wallet_from( array() ) );

            return array();
        }

        private function request_ai_prices() {
            if ( ! StockPack::get_instance()->settings->get_api_key() ) {
                return array();
            }

            $response = $this->call( 'GET', 'generate/prices' );

            if ( ! isset( $response->data ) ) {
                return array();
            }

            $prices = json_decode( wp_json_encode( $response->data ), true );

            return is_array( $prices ) ? $prices : array();
        }

        public function forget_ai_prices() {
            delete_transient( 'stockpack_ai_prices' );
            delete_transient( 'stockpack_ai_wallet' );
        }

        private function remember_failure( $transient, $value ) {
            if ( false === get_transient( $transient ) ) {
                set_transient( $transient, $value, 15 * MINUTE_IN_SECONDS );
            }
        }

        private function wallet_from( $prices ) {
            $wallet  = isset( $prices['wallet'] ) && is_array( $prices['wallet'] ) ? $prices['wallet'] : array();
            $balance = isset( $wallet['balance'] ) ? (int) $wallet['balance'] : null;

            return array(
                'mode'         => isset( $wallet['mode'] ) ? $wallet['mode'] : 'byok',
                'balance'      => $balance,
                'balance_text' => null === $balance ? '' : number_format_i18n( $balance ),
                'top_up_url'   => ! empty( $wallet['top_up_url'] ) ? $wallet['top_up_url'] : $this->dashboard_url( 'billing/credits' ),
                'connect_url'  => $this->dashboard_url( 'providers' ),
            );
        }

        private function with_wallet( $data ) {
            $wallet = $this->get_ai_wallet();

            if ( 'managed' === $wallet['mode'] ) {
                $data->wallet = $this->get_ai_wallet( true );
            }

            return $data;
        }

        public function image( $media_id, $post_id, $description = '', $search = '', $must_license = 0, $provider = 0, $new_filename = '' ) {

            do_action( 'stockpack_before_attachment_download', $provider,$new_filename, $media_id, $must_license );

            $big_image_threshold = (int) apply_filters( 'big_image_size_threshold', 2560, array( 0, 0 ), '', 0 );

            $image = $this->call( 'GET', 'images/download',
                array(
                    'id'           => $media_id,
                    'must_license' => $must_license,
                    'provider'     => $provider,
                    'min_width'=> $big_image_threshold,
                    'min_height'=> $big_image_threshold,
                )
            );

            if ( ! isset( $image->data->download ) ) {
                if ( is_wp_error( $image ) ) {
                    return $image;
                }

                return $this->handle_download_errors( $image->data );
            }

            $filename = $this->getFilename($image, $new_filename, $must_license);

            $caption = $image->data->caption ?: '';
            $attachment_id = $this->upload_remote_image_and_attach( $image->data->download, $post_id, $description, $filename,$image, $search, $caption  );
            if ( is_wp_error( $attachment_id ) ) {
                return $attachment_id;
            }
            if ( ! $attachment_id ) {
                return new WP_Error( 'upload_failure', __( 'There has been a problem with the upload. Please try again', 'stockpack' ) );
            }

            update_post_meta( $attachment_id, 'stockpack_id', $media_id );

            return $attachment_id;
        }

        private function handle_license_errors( $response ) {
            if ( isset( $response->code ) ) {
                switch ( $response->code ) {
                    case 'token_expired':
                        return new WP_Error( 'license_cost_failure', __( 'Please reconnect the account on StockPack, the permissions have expired. Go the providers page on stockpack.co/providers', 'stockpack' ) );
                }

                if ( ! empty( $response->message ) ) {
                    return new WP_Error( $response->code, $response->message );
                }
            }

            return new WP_Error( 'license_cost_failure', __( 'There has been a problem fetching the cost. Please try to reconnect the account on the providers page on stockpack.co/providers', 'stockpack' ) );
        }

        private function handle_download_errors( $response ) {
            if ( isset( $response->code ) ) {
                switch ( $response->code ) {
                    case 'token_expired':
                        return new WP_Error( 'token_expired', __( 'Please reconnect the account on StockPack, the permissions have expired. Go the providers page on stockpack.co/providers', 'stockpack' ) );
                }

                if ( ! empty( $response->message ) ) {
                    return new WP_Error( $response->code, $response->message );
                }
            }

            return new WP_Error( 'download_failure', __( 'There has been a problem with the download. Try to reconnect the account for the provider on StockPack. If the issue persists, contact stockpack support.', 'stockpack' ) );
        }

        private function handle_search_errors( $response ) {
            if ( isset( $response->code ) ) {
                switch ( $response->code ) {
                    case 'token_expired':
                        return new WP_Error( 'token_expired', __( 'Please reconnect the account on stockpack, the permissions have expired. Go to the providers page on stockpack.co/providers', 'stockpack' ) );
                }
            }

            return new WP_Error( 'search_failure', __( 'There has been a problem with the api, please check the accounts on the providers page in stockpack.co/providers', 'stockpack' ) );

        }


        /**
         * @param       $method
         * @param       $path
         * @param array $query
         *
         * @return mixed|null
         */
        private function call( $method, $path, $query = [] ) {
            /** @var StockPack $stockpack */
            $stockpack = StockPack::get_instance();


            if ( ! isset( $query['key'] ) ) {
                $api_key = $stockpack->settings->get_api_key();
                if ( $api_key ) {
                    $query = array_merge( $query,
                        [
                            'api_token' => $api_key
                        ]
                    );
                } else {
                    $path .= '-trial';
                }
            }

            $query = array_merge( $query,
                [
                    'referral'    => get_bloginfo( 'url' ),
                    'safe_search' => $stockpack->settings->get_safe_search(),
                    'user_data'   => $stockpack->settings->get_license_state(),
                ]
            );

            $url     = $this->url . '/' . self::VERSION . '/' . $path;
            $is_post = 'post' === strtolower( $method );

            if ( ! $is_post ) {
                $url .= '?' . http_build_query( $query );
            }

            do_action( 'stockpack_before_api_request', $url, $query );

            $headers = array( 'Accept' => 'application/json' );

            if ( $is_post ) {
                $response = wp_remote_post( $url, array(
                    'timeout'   => 20,
                    'sslverify' => false,
                    'headers'   => $headers,
                    'body'      => $query,
                ) );
            } else {
                $response = wp_remote_get( $url, array(
                    'timeout'   => apply_filters( 'stockpack_api_timeout', $this->timeout_for( $path ), $path ),
                    'sslverify' => false,
                    'headers'   => $headers,
                ) );
            }

            do_action( 'stockpack_after_api_request', $url, $query, $response );

            if ( is_wp_error( $response ) ) {
                return $response;
            }

            $response_code = wp_remote_retrieve_response_code( $response );
            if ( $response_code !== 200 ) {
                switch ( $response_code ) {
                    case 429: // too many requests
                        return $this->limit_exceeded( $response );
                    case 401: // access denied
                        return $this->invalid_token( $response );
                    default:
                        return $this->server_error( $response, $response_code );
                }
            }

            $response_body = wp_remote_retrieve_body( $response );

            return json_decode( $response_body );
        }

        private function timeout_for( $path ) {
            return strpos( $path, 'images/download' ) === 0 ? 30 : 10;
        }

        private function error_payload( $error ) {
            $payload = array(
                'code'    => $error->get_error_code(),
                'message' => $error->get_error_message(),
            );
            $wallet  = $this->get_ai_wallet();

            if ( 'insufficient_credits' === $payload['code'] ) {
                $data                 = $error->get_error_data();
                $payload['link']      = ! empty( $data->top_up_url ) ? $data->top_up_url : $wallet['top_up_url'];
                $payload['link_text'] = __( 'Top up credits', 'stockpack' );
            }

            if ( 'managed' === $wallet['mode'] ) {
                $payload['wallet'] = $this->get_ai_wallet( true );
            }

            return $payload;
        }

        private function server_error( $response, $response_code ) {
            $body = json_decode( wp_remote_retrieve_body( $response ) );

            if ( ! empty( $body->message ) ) {
                return new WP_Error( ! empty( $body->code ) ? $body->code : 1, $body->message, $body );
            }

            return new WP_Error( 1, sprintf(
                /* translators: %d: HTTP status code returned by the StockPack API */
                __( 'The StockPack server returned an error (HTTP %d). If this keeps happening, contact StockPack support.', 'stockpack' ),
                $response_code
            ) );
        }

        private function limit_exceeded( $response ) {
            $codes = array(
                'paid'      => 'premium_limit_reached',
                'free'      => 'free_limit_reached',
                'anonymous' => 'anonymous_limit_reached',
            );

            $plan        = $this->plan_for( wp_remote_retrieve_header( $response, 'x-ratelimit-limit' ) );
            $retry_after = wp_remote_retrieve_header( $response, 'retry-after' );
            $retry_after = $this->human_seconds( $retry_after );
            $retry_after = '<span class ="stockpack-timer">' . $retry_after . '</span>';

            return new WP_Error( $codes[ $plan ], __( 'Request limit reached, the reset will be in ', 'stockpack' ) . $retry_after );
        }

        private function plan_for( $limit ) {
            if ( (int) $limit > 50 ) {
                return 'paid';
            }

            return StockPack::get_instance()->settings->get_api_key() ? 'free' : 'anonymous';
        }

        private function invalid_token( $response ) {
            return new WP_Error( 'invalid_token', __( 'Request denied. Please check your token!', 'stockpack' ) );
        }

        private function support_caption_translation( $caption ) {
            if ( ! $caption ) {
                return '';
            }

            $caption = str_replace( 'Photo by', __( 'Photo by', 'stockpack' ), $caption );
            $caption = str_replace( ' on ', _x( ' on ', 'Make sure to keep the space', 'stockpack' ), $caption );

            return $caption;
        }

        /**
         * @param        $image_url
         * @param        $parent_id
         *
         * @param        $description
         *
         * @param        $name
         * @param string $search
         *
         * @param string $caption
         *
         * @return bool|int|WP_Error
         */
        private function upload_remote_image_and_attach( $image_url, $parent_id, $description, $name, $image, $search = '', $caption = '' ) {

            $get = wp_remote_get( $image_url, array(
                    'timeout' => apply_filters( 'stockpack_download_timeout', 30 )
                )
            );
            if ( is_wp_error( $get ) ) {
                return new WP_Error( 100, __( 'Image download failed, please try again. Errors:', 'stockpack' ) . PHP_EOL . $get->get_error_message() );
            }
            $type = wp_remote_retrieve_header( $get, 'content-type' );
            if ( ! $type ) {
                $type = wp_check_filetype( $name )['type'];
            }
            if ( ! $type ) {
                return new WP_Error( 100, __( 'Image type couldn\'t be determined', 'stockpack' ) );
            }
            $name = $this->update_extension( $name, $type );

            $name = apply_filters( 'stockpack_attachment_filename', $name, $image );

            $mirror = wp_upload_bits( $name, '', wp_remote_retrieve_body( $get ) );
            $attachment = array(
                'post_title'     => $this->strip_extension($name),
                'post_content'   => $description,
                'post_excerpt'   => apply_filters( 'stockpack_caption', $this->support_caption_translation( $caption ), $image ),
                'post_mime_type' => $type
            );
            $attach_id = wp_insert_attachment( $attachment, $mirror['file'], $parent_id );
            require_once( ABSPATH . 'wp-admin/includes/image.php' );

            // An upscale that WordPress immediately scales back down is an
            // upscale the user paid for and did not get, so the threshold is
            // lifted for the result of one. Priority 999 so it wins over a theme
            // or plugin that lowers it.
            $is_upscale = isset( $image->data->meta->action ) && 'upscale' === $image->data->meta->action;

            if ( $is_upscale ) {
                add_filter( 'big_image_size_threshold', '__return_false', 999 );
            }

            $attach_data = wp_generate_attachment_metadata( $attach_id, $mirror['file'] );
            wp_update_attachment_metadata( $attach_id, $attach_data );

            if ( $is_upscale ) {
                remove_filter( 'big_image_size_threshold', '__return_false', 999 );
            }
            update_post_meta( $attach_id, '_wp_attachment_image_alt', $description );
            $this->store_attachment_meta($attach_id,$image);

            do_action( 'stockpack_after_attachment_uploaded', $attach_id, $image );

            return $attach_id;

        }

        private function store_attachment_meta($attach_id, $image){
            $data = $image->data;
            $meta = isset($data->meta) ? $data->meta : new stdClass();
            update_post_meta($attach_id,'stockpack_media_id',$data->id);
            update_post_meta($attach_id,'stockpack_provider',isset($meta->provider) ? $meta->provider : '');
            update_post_meta($attach_id,'stockpack_provider_slug',isset($data->provider) ? $data->provider : '');
            update_post_meta($attach_id,'stockpack_author_url',isset($meta->author_url) ? $meta->author_url : '');
            update_post_meta($attach_id,'stockpack_author_name',isset($meta->author_name) ? $meta->author_name : '');
            update_post_meta($attach_id,'stockpack_image_url',isset($meta->image_url) ? $meta->image_url : '');
            update_post_meta($attach_id,'stockpack_download_timestamp',time());
            if(!empty($data->license_record_id)){
                update_post_meta($attach_id,'stockpack_license_record_id',(int) $data->license_record_id);
            }
        }

        /**
         * @return mixed
         */
        private function get_domain() {
            $url = get_bloginfo( 'url' );
            $parse = wp_parse_url( $url );

            return strtok( $parse['host'], '.' );
        }


        private function human_seconds( $seconds, $separator = ":" ) {
            return sprintf( "%02d%s%02d%s%02d", floor( $seconds / 3600 ), $separator, ( $seconds / 60 ) % 60, $separator, $seconds % 60 );
        }

        private function update_extension( $name, $mime ) {
            $name = explode( '.', $name );
            $extension = $this->mime2ext( $mime );
            if ( $extension ) {
                return $name[0] . '.' . $extension;
            }

            return $name[0] . '.' . $name[1];

        }

        private function strip_extension( $name ) {
            $name = explode( '.', $name );
            return $name[0];
        }

        private function getFilename($image, $new_filename, $must_license)
        {
            $stockpack = StockPack::get_instance();

            $filename = $this->build_filename(
                $image->data->name,
                $image->data->provider,
                $image->data->id,
                $stockpack->settings->get_file_name_source()
            );

            if($new_filename) {
                $filename = $new_filename;
            }

            if(!$this->is_provider_premium($image->data->provider) || $must_license) {
                return $filename;
            }

            if($stockpack->settings->add_license_state_to_filename()==='yes') {
                $filename = '--sto--placeholder--' . $image->data->provider.'--'.$image->data->id.'--'.$filename;
            }

            return $filename;
        }

        public function build_filename( $name, $provider, $id, $source ) {
            $id = (string) $id;

            if ( 'title' === $source || '' === $id ) {
                return $name;
            }

            $extension = pathinfo( $name, PATHINFO_EXTENSION );
            $base = $this->provider_file_label( $provider ) . '_' . $id;

            if ( 'title_file_number' === $source ) {
                $title = preg_replace( '/-stockpack(-[a-z0-9]+)*$/i', '', $this->strip_extension( $name ) );
                $title = trim( mb_substr( sanitize_file_name( $title ), 0, 120 ), '.-_' );
                $base = $title ? $base . '-' . $title : $base;
            }

            return sanitize_file_name( $extension ? $base . '.' . $extension : $base );
        }

        private function provider_file_label( $provider ) {
            $labels = array(
                'adobe_stock'    => 'AdobeStock',
                'deposit_photos' => 'Depositphotos',
                'freepik'        => 'Freepik',
                'getty'          => 'GettyImages',
                'istock'         => 'iStock',
                'magnific'       => 'Magnific',
                'magnific_ai'    => 'MagnificAI',
                'pexels'         => 'Pexels',
                'pixabay'        => 'Pixabay',
                'unsplash'       => 'Unsplash',
            );

            if ( isset( $labels[ $provider ] ) ) {
                return $labels[ $provider ];
            }

            return str_replace( ' ', '', ucwords( str_replace( array( '_', '-' ), ' ', (string) $provider ) ) );
        }

        public function debug_wp_remote_post_and_get_request( $response, $context, $class, $r, $url ) {
            error_log( '------------------------------' );
            error_log( $url );
            error_log( json_encode( $response ) );
            error_log( $class );
            error_log( $context );
            error_log( json_encode( $r ) );
        }

        private function mime2ext( $mime ) {
            $mime = str_replace( ';charset=UTF-8', '', $mime );
            $mime_map = [
                'video/3gpp2'                                                               => '3g2',
                'video/3gp'                                                                 => '3gp',
                'video/3gpp'                                                                => '3gp',
                'application/x-compressed'                                                  => '7zip',
                'audio/x-acc'                                                               => 'aac',
                'audio/ac3'                                                                 => 'ac3',
                'application/postscript'                                                    => 'ai',
                'audio/x-aiff'                                                              => 'aif',
                'audio/aiff'                                                                => 'aif',
                'audio/x-au'                                                                => 'au',
                'video/x-msvideo'                                                           => 'avi',
                'video/msvideo'                                                             => 'avi',
                'video/avi'                                                                 => 'avi',
                'application/x-troff-msvideo'                                               => 'avi',
                'application/macbinary'                                                     => 'bin',
                'application/mac-binary'                                                    => 'bin',
                'application/x-binary'                                                      => 'bin',
                'application/x-macbinary'                                                   => 'bin',
                'image/bmp'                                                                 => 'bmp',
                'image/x-bmp'                                                               => 'bmp',
                'image/x-bitmap'                                                            => 'bmp',
                'image/x-xbitmap'                                                           => 'bmp',
                'image/x-win-bitmap'                                                        => 'bmp',
                'image/x-windows-bmp'                                                       => 'bmp',
                'image/ms-bmp'                                                              => 'bmp',
                'image/x-ms-bmp'                                                            => 'bmp',
                'application/bmp'                                                           => 'bmp',
                'application/x-bmp'                                                         => 'bmp',
                'application/x-win-bitmap'                                                  => 'bmp',
                'application/cdr'                                                           => 'cdr',
                'application/coreldraw'                                                     => 'cdr',
                'application/x-cdr'                                                         => 'cdr',
                'application/x-coreldraw'                                                   => 'cdr',
                'image/cdr'                                                                 => 'cdr',
                'image/x-cdr'                                                               => 'cdr',
                'zz-application/zz-winassoc-cdr'                                            => 'cdr',
                'application/mac-compactpro'                                                => 'cpt',
                'application/pkix-crl'                                                      => 'crl',
                'application/pkcs-crl'                                                      => 'crl',
                'application/x-x509-ca-cert'                                                => 'crt',
                'application/pkix-cert'                                                     => 'crt',
                'text/css'                                                                  => 'css',
                'text/x-comma-separated-values'                                             => 'csv',
                'text/comma-separated-values'                                               => 'csv',
                'application/vnd.msexcel'                                                   => 'csv',
                'application/x-director'                                                    => 'dcr',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document'   => 'docx',
                'application/x-dvi'                                                         => 'dvi',
                'message/rfc822'                                                            => 'eml',
                'application/x-msdownload'                                                  => 'exe',
                'video/x-f4v'                                                               => 'f4v',
                'audio/x-flac'                                                              => 'flac',
                'video/x-flv'                                                               => 'flv',
                'image/gif'                                                                 => 'gif',
                'application/gpg-keys'                                                      => 'gpg',
                'application/x-gtar'                                                        => 'gtar',
                'application/x-gzip'                                                        => 'gzip',
                'application/mac-binhex40'                                                  => 'hqx',
                'application/mac-binhex'                                                    => 'hqx',
                'application/x-binhex40'                                                    => 'hqx',
                'application/x-mac-binhex40'                                                => 'hqx',
                'text/html'                                                                 => 'html',
                'image/x-icon'                                                              => 'ico',
                'image/x-ico'                                                               => 'ico',
                'image/vnd.microsoft.icon'                                                  => 'ico',
                'text/calendar'                                                             => 'ics',
                'application/java-archive'                                                  => 'jar',
                'application/x-java-application'                                            => 'jar',
                'application/x-jar'                                                         => 'jar',
                'image/jp2'                                                                 => 'jp2',
                'video/mj2'                                                                 => 'jp2',
                'image/jpx'                                                                 => 'jp2',
                'image/jpm'                                                                 => 'jp2',
                'image/jpeg'                                                                => 'jpg',
                'image/pjpeg'                                                               => 'jpg',
                'application/x-javascript'                                                  => 'js',
                'application/json'                                                          => 'json',
                'text/json'                                                                 => 'json',
                'application/vnd.google-earth.kml+xml'                                      => 'kml',
                'application/vnd.google-earth.kmz'                                          => 'kmz',
                'text/x-log'                                                                => 'log',
                'audio/x-m4a'                                                               => 'm4a',
                'application/vnd.mpegurl'                                                   => 'm4u',
                'audio/midi'                                                                => 'mid',
                'application/vnd.mif'                                                       => 'mif',
                'video/quicktime'                                                           => 'mov',
                'video/x-sgi-movie'                                                         => 'movie',
                'audio/mpeg'                                                                => 'mp3',
                'audio/mpg'                                                                 => 'mp3',
                'audio/mpeg3'                                                               => 'mp3',
                'audio/mp3'                                                                 => 'mp3',
                'video/mp4'                                                                 => 'mp4',
                'video/mpeg'                                                                => 'mpeg',
                'application/oda'                                                           => 'oda',
                'audio/ogg'                                                                 => 'ogg',
                'video/ogg'                                                                 => 'ogg',
                'application/ogg'                                                           => 'ogg',
                'application/x-pkcs10'                                                      => 'p10',
                'application/pkcs10'                                                        => 'p10',
                'application/x-pkcs12'                                                      => 'p12',
                'application/x-pkcs7-signature'                                             => 'p7a',
                'application/pkcs7-mime'                                                    => 'p7c',
                'application/x-pkcs7-mime'                                                  => 'p7c',
                'application/x-pkcs7-certreqresp'                                           => 'p7r',
                'application/pkcs7-signature'                                               => 'p7s',
                'application/pdf'                                                           => 'pdf',
                'application/octet-stream'                                                  => 'pdf',
                'application/x-x509-user-cert'                                              => 'pem',
                'application/x-pem-file'                                                    => 'pem',
                'application/pgp'                                                           => 'pgp',
                'application/x-httpd-php'                                                   => 'php',
                'application/php'                                                           => 'php',
                'application/x-php'                                                         => 'php',
                'text/php'                                                                  => 'php',
                'text/x-php'                                                                => 'php',
                'application/x-httpd-php-source'                                            => 'php',
                'image/png'                                                                 => 'png',
                'image/x-png'                                                               => 'png',
                'application/powerpoint'                                                    => 'ppt',
                'application/vnd.ms-powerpoint'                                             => 'ppt',
                'application/vnd.ms-office'                                                 => 'ppt',
                'application/msword'                                                        => 'doc',
                'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
                'application/x-photoshop'                                                   => 'psd',
                'image/vnd.adobe.photoshop'                                                 => 'psd',
                'audio/x-realaudio'                                                         => 'ra',
                'audio/x-pn-realaudio'                                                      => 'ram',
                'application/x-rar'                                                         => 'rar',
                'application/rar'                                                           => 'rar',
                'application/x-rar-compressed'                                              => 'rar',
                'audio/x-pn-realaudio-plugin'                                               => 'rpm',
                'application/x-pkcs7'                                                       => 'rsa',
                'text/rtf'                                                                  => 'rtf',
                'text/richtext'                                                             => 'rtx',
                'video/vnd.rn-realvideo'                                                    => 'rv',
                'application/x-stuffit'                                                     => 'sit',
                'application/smil'                                                          => 'smil',
                'text/srt'                                                                  => 'srt',
                'image/svg+xml'                                                             => 'svg',
                'application/x-shockwave-flash'                                             => 'swf',
                'application/x-tar'                                                         => 'tar',
                'application/x-gzip-compressed'                                             => 'tgz',
                'image/tiff'                                                                => 'tiff',
                'text/plain'                                                                => 'txt',
                'text/x-vcard'                                                              => 'vcf',
                'application/videolan'                                                      => 'vlc',
                'text/vtt'                                                                  => 'vtt',
                'audio/x-wav'                                                               => 'wav',
                'audio/wave'                                                                => 'wav',
                'audio/wav'                                                                 => 'wav',
                'application/wbxml'                                                         => 'wbxml',
                'video/webm'                                                                => 'webm',
                'audio/x-ms-wma'                                                            => 'wma',
                'application/wmlc'                                                          => 'wmlc',
                'video/x-ms-wmv'                                                            => 'wmv',
                'video/x-ms-asf'                                                            => 'wmv',
                'application/xhtml+xml'                                                     => 'xhtml',
                'application/excel'                                                         => 'xl',
                'application/msexcel'                                                       => 'xls',
                'application/x-msexcel'                                                     => 'xls',
                'application/x-ms-excel'                                                    => 'xls',
                'application/x-excel'                                                       => 'xls',
                'application/x-dos_ms_excel'                                                => 'xls',
                'application/xls'                                                           => 'xls',
                'application/x-xls'                                                         => 'xls',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'         => 'xlsx',
                'application/vnd.ms-excel'                                                  => 'xlsx',
                'application/xml'                                                           => 'xml',
                'text/xml'                                                                  => 'xml',
                'text/xsl'                                                                  => 'xsl',
                'application/xspf+xml'                                                      => 'xspf',
                'application/x-compress'                                                    => 'z',
                'application/x-zip'                                                         => 'zip',
                'application/zip'                                                           => 'zip',
                'application/x-zip-compressed'                                              => 'zip',
                'application/s-compressed'                                                  => 'zip',
                'multipart/x-zip'                                                           => 'zip',
                'text/x-scriptzsh'                                                          => 'zsh',
                'application/illustrator'                                                   => 'ai',
                'application/eps'                                                           => 'eps',
                'application/x-eps'                                                         => 'eps',
                'image/eps'                                                                 => 'eps',
                'image/x-eps'                                                               => 'eps'
            ];

            return isset( $mime_map[ $mime ] ) === true ? $mime_map[ $mime ] : false;
        }



    }

    $GLOBALS['stockpack_query'] = StockpackQuery::get_instance();
}
