<?php
/**
 * Plugin Name:       WC Order Webhook & SEO
 * Description:       Adds a "Delivery Notes / Tax ID" checkout field, sends signed HMAC-SHA256 order webhooks, and outputs clean Product JSON-LD with canonical and meta description safeguards.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * Author:            Josefa Ogalde Martínez
 * Author URI:        https://github.com/JosefaOgalde
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wc-order-webhook-seo
 *
 * @package WC_Order_Webhook_SEO
 */

declare(strict_types=1);

// Block direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Order_Webhook_SEO' ) ) :

	/**
	 * Main plugin class.
	 */
	final class WC_Order_Webhook_SEO {

		public const VERSION     = '1.0.0';
		public const OPTION_KEY  = 'wc_owse_settings';
		public const META_NOTES  = '_wc_owse_delivery_notes';
		public const FIELD_KEY   = 'wc_owse_delivery_notes';
		public const PAGE_SLUG   = 'wc-owse-settings';
		public const TEST_ACTION = 'wc_owse_test_webhook';

		/** Order statuses (without the "wc-" prefix) that trigger the webhook. */
		private const TRIGGER_STATUSES = array( 'processing', 'completed' );

		private static ?self $instance = null;

		public static function instance(): self {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		private function __construct() {
			add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );
			add_action( 'plugins_loaded', array( $this, 'boot' ), 20 );
		}

		/** Declare compatibility with High-Performance Order Storage. */
		public function declare_hpos_compatibility(): void {
			if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			}
		}

		/** Register hooks once WooCommerce is available. */
		public function boot(): void {
			if ( ! class_exists( 'WooCommerce' ) ) {
				add_action( 'admin_notices', array( $this, 'missing_woocommerce_notice' ) );
				return;
			}

			// Checkout field.
			add_filter( 'woocommerce_checkout_fields', array( $this, 'add_checkout_field' ) );
			add_action( 'woocommerce_checkout_create_order', array( $this, 'save_checkout_field' ), 10, 2 );
			add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'render_admin_order_field' ) );
			add_filter( 'woocommerce_email_order_meta_fields', array( $this, 'add_email_field' ), 10, 3 );

			// Webhook.
			add_action( 'woocommerce_order_status_changed', array( $this, 'maybe_send_webhook' ), 10, 4 );

			// Settings.
			add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
			add_action( 'admin_init', array( $this, 'register_settings' ) );
			add_action( 'admin_post_' . self::TEST_ACTION, array( $this, 'handle_test_webhook' ) );

			// Technical SEO.
			add_action( 'wp', array( $this, 'maybe_replace_core_product_schema' ) );
			add_action( 'wp_head', array( $this, 'output_seo_head' ), 1 );
			add_action( 'wp_head', array( $this, 'output_product_json_ld' ), 20 );
		}

		public function missing_woocommerce_notice(): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>' .
				esc_html__( 'WC Order Webhook & SEO requires WooCommerce to be installed and active.', 'wc-order-webhook-seo' ) .
				'</p></div>';
		}

		/* ------------------------------------------------------------------
		 * Settings
		 * ------------------------------------------------------------------ */

		/** @return array{webhook_url:string,secret:string,field_label:string,field_required:string,enable_seo:string} */
		public static function get_settings(): array {
			$defaults = array(
				'webhook_url'    => '',
				'secret'         => '',
				'field_label'    => __( 'Delivery Notes / Tax ID', 'wc-order-webhook-seo' ),
				'field_required' => 'no',
				'enable_seo'     => 'yes',
			);
			$saved = get_option( self::OPTION_KEY, array() );
			return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
		}

		public function register_settings_page(): void {
			add_submenu_page(
				'woocommerce',
				__( 'Order Webhook & SEO', 'wc-order-webhook-seo' ),
				__( 'Order Webhook & SEO', 'wc-order-webhook-seo' ),
				'manage_woocommerce',
				self::PAGE_SLUG,
				array( $this, 'render_settings_page' )
			);
		}

		public function register_settings(): void {
			register_setting(
				'wc_owse_group',
				self::OPTION_KEY,
				array(
					'type'              => 'array',
					'sanitize_callback' => array( $this, 'sanitize_settings' ),
					'default'           => array(),
				)
			);
		}

		/**
		 * Sanitize settings. Core's Settings API verifies the nonce and capability
		 * (options.php) before this callback runs.
		 *
		 * @param mixed $input Raw submitted value.
		 * @return array<string,string>
		 */
		public function sanitize_settings( $input ): array {
			$input    = is_array( $input ) ? $input : array();
			$current  = self::get_settings();
			$clean    = $current;
			$url      = isset( $input['webhook_url'] ) ? esc_url_raw( trim( (string) $input['webhook_url'] ) ) : '';
			$is_https = 0 === strpos( $url, 'https://' );

			if ( '' !== $url && ! wp_http_validate_url( $url ) ) {
				add_settings_error( self::OPTION_KEY, 'invalid_url', __( 'The webhook URL is not valid.', 'wc-order-webhook-seo' ) );
				$url = $current['webhook_url'];
			} elseif ( '' !== $url && ! $is_https && 'production' === wp_get_environment_type() ) {
				add_settings_error( self::OPTION_KEY, 'insecure_url', __( 'Production webhooks must use HTTPS.', 'wc-order-webhook-seo' ) );
				$url = $current['webhook_url'];
			}

			$label = isset( $input['field_label'] ) ? sanitize_text_field( (string) $input['field_label'] ) : '';

			$clean['webhook_url']    = $url;
			$clean['secret']         = isset( $input['secret'] ) ? sanitize_text_field( (string) $input['secret'] ) : '';
			$clean['field_label']    = '' !== $label ? $label : $current['field_label'];
			$clean['field_required'] = ! empty( $input['field_required'] ) ? 'yes' : 'no';
			$clean['enable_seo']     = ! empty( $input['enable_seo'] ) ? 'yes' : 'no';

			return $clean;
		}

		public function render_settings_page(): void {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'You do not have permission to access this page.', 'wc-order-webhook-seo' ) );
			}
			$settings = self::get_settings();
			$name     = self::OPTION_KEY;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status flag, whitelisted below.
			$test = isset( $_GET['wc_owse_test'] ) ? sanitize_key( wp_unslash( $_GET['wc_owse_test'] ) ) : '';
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'Order Webhook & SEO', 'wc-order-webhook-seo' ); ?></h1>

				<?php if ( 'ok' === $test ) : ?>
					<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Test webhook delivered successfully.', 'wc-order-webhook-seo' ); ?></p></div>
				<?php elseif ( 'fail' === $test ) : ?>
					<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Test webhook failed. Check the URL, secret and the WooCommerce logs (source: wc-order-webhook-seo).', 'wc-order-webhook-seo' ); ?></p></div>
				<?php endif; ?>

				<?php settings_errors( self::OPTION_KEY ); ?>

				<form method="post" action="options.php">
					<?php settings_fields( 'wc_owse_group' ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="wc_owse_webhook_url"><?php esc_html_e( 'Webhook URL', 'wc-order-webhook-seo' ); ?></label></th>
							<td>
								<input type="url" class="regular-text" id="wc_owse_webhook_url" name="<?php echo esc_attr( $name ); ?>[webhook_url]" value="<?php echo esc_attr( $settings['webhook_url'] ); ?>" placeholder="https://hooks.example.com/orders">
								<p class="description"><?php esc_html_e( 'Receives a signed JSON POST when an order becomes Processing or Completed.', 'wc-order-webhook-seo' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="wc_owse_secret"><?php esc_html_e( 'Signing secret', 'wc-order-webhook-seo' ); ?></label></th>
							<td>
								<input type="password" class="regular-text" id="wc_owse_secret" autocomplete="new-password" name="<?php echo esc_attr( $name ); ?>[secret]" value="<?php echo esc_attr( $settings['secret'] ); ?>">
								<p class="description"><?php esc_html_e( 'Used to compute the HMAC-SHA256 signature. Webhooks are not sent without a secret.', 'wc-order-webhook-seo' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="wc_owse_field_label"><?php esc_html_e( 'Checkout field label', 'wc-order-webhook-seo' ); ?></label></th>
							<td><input type="text" class="regular-text" id="wc_owse_field_label" name="<?php echo esc_attr( $name ); ?>[field_label]" value="<?php echo esc_attr( $settings['field_label'] ); ?>"></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Field required', 'wc-order-webhook-seo' ); ?></th>
							<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[field_required]" value="1" <?php checked( 'yes', $settings['field_required'] ); ?>> <?php esc_html_e( 'Customers must fill in this field', 'wc-order-webhook-seo' ); ?></label></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Technical SEO', 'wc-order-webhook-seo' ); ?></th>
							<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enable_seo]" value="1" <?php checked( 'yes', $settings['enable_seo'] ); ?>> <?php esc_html_e( 'Output Product JSON-LD and canonical / meta description safeguards', 'wc-order-webhook-seo' ); ?></label></td>
						</tr>
					</table>
					<?php submit_button(); ?>
				</form>

				<h2><?php esc_html_e( 'Send a test webhook', 'wc-order-webhook-seo' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::TEST_ACTION ); ?>">
					<?php wp_nonce_field( self::TEST_ACTION ); ?>
					<?php submit_button( __( 'Send test event', 'wc-order-webhook-seo' ), 'secondary' ); ?>
				</form>
			</div>
			<?php
		}

		public function handle_test_webhook(): void {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'You do not have permission to do this.', 'wc-order-webhook-seo' ), 403 );
			}
			check_admin_referer( self::TEST_ACTION );

			$payload = array(
				'event'     => 'webhook.test',
				'timestamp' => gmdate( 'c' ),
				'site'      => array(
					'name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
					'url'  => home_url( '/' ),
				),
			);
			$ok = $this->deliver( 'webhook.test', $payload );

			wp_safe_redirect(
				add_query_arg(
					'wc_owse_test',
					$ok ? 'ok' : 'fail',
					admin_url( 'admin.php?page=' . self::PAGE_SLUG )
				)
			);
			exit;
		}

		/* ------------------------------------------------------------------
		 * Checkout field
		 * ------------------------------------------------------------------ */

		/**
		 * @param array<string,array<string,array<string,mixed>>> $fields Checkout fields.
		 * @return array<string,array<string,array<string,mixed>>>
		 */
		public function add_checkout_field( array $fields ): array {
			$settings = self::get_settings();

			$fields['order'][ self::FIELD_KEY ] = array(
				'type'        => 'textarea',
				'label'       => $settings['field_label'],
				'placeholder' => __( 'Gate code, preferred time, or your tax ID for the invoice', 'wc-order-webhook-seo' ),
				'required'    => 'yes' === $settings['field_required'],
				'class'       => array( 'form-row-wide' ),
				'priority'    => 95,
				'maxlength'   => 500,
			);
			return $fields;
		}

		/**
		 * Persist the field to order meta. WooCommerce has already verified the
		 * checkout nonce; the value is read from its validated $data array.
		 *
		 * @param \WC_Order           $order Order being created.
		 * @param array<string,mixed> $data  Posted checkout data.
		 */
		public function save_checkout_field( \WC_Order $order, array $data ): void {
			if ( empty( $data[ self::FIELD_KEY ] ) ) {
				return;
			}
			$value = sanitize_textarea_field( wp_unslash( (string) $data[ self::FIELD_KEY ] ) );
			$value = mb_substr( $value, 0, 500 );
			if ( '' !== $value ) {
				$order->update_meta_data( self::META_NOTES, $value );
			}
		}

		public function render_admin_order_field( \WC_Order $order ): void {
			$value = (string) $order->get_meta( self::META_NOTES );
			if ( '' === $value ) {
				return;
			}
			$settings = self::get_settings();
			echo '<p><strong>' . esc_html( $settings['field_label'] ) . ':</strong><br>' . nl2br( esc_html( $value ) ) . '</p>';
		}

		/**
		 * @param array<string,array<string,string>> $fields     Email meta fields.
		 * @param bool                               $sent_to_admin Whether the email goes to the admin.
		 * @param \WC_Order                          $order      Order.
		 * @return array<string,array<string,string>>
		 */
		public function add_email_field( array $fields, bool $sent_to_admin, $order ): array {
			if ( ! $sent_to_admin || ! $order instanceof \WC_Order ) {
				return $fields;
			}
			$value = (string) $order->get_meta( self::META_NOTES );
			if ( '' !== $value ) {
				$settings                  = self::get_settings();
				$fields[ self::FIELD_KEY ] = array(
					'label' => $settings['field_label'],
					'value' => $value,
				);
			}
			return $fields;
		}

		/* ------------------------------------------------------------------
		 * Webhook
		 * ------------------------------------------------------------------ */

		/**
		 * Send the webhook on a transition to processing / completed.
		 *
		 * @param int       $order_id   Order ID.
		 * @param string    $old_status Previous status (no "wc-" prefix).
		 * @param string    $new_status New status (no "wc-" prefix).
		 * @param \WC_Order $order      Order.
		 */
		public function maybe_send_webhook( $order_id, $old_status, $new_status, $order ): void {
			if ( ! in_array( $new_status, self::TRIGGER_STATUSES, true ) || ! $order instanceof \WC_Order ) {
				return;
			}

			// Idempotency: deliver each status event at most once per order.
			$sent_key = '_wc_owse_sent_' . $new_status;
			if ( $order->get_meta( $sent_key ) ) {
				return;
			}

			$event   = 'order.' . $new_status;
			$payload = $this->build_order_payload( $order, $event, (string) $old_status );

			if ( $this->deliver( $event, $payload ) ) {
				$order->update_meta_data( $sent_key, gmdate( 'c' ) );
				$order->add_order_note( sprintf(
					/* translators: %s: event name. */
					esc_html__( 'Webhook delivered: %s', 'wc-order-webhook-seo' ),
					$event
				) );
				$order->save();
			} else {
				$order->add_order_note( sprintf(
					/* translators: %s: event name. */
					esc_html__( 'Webhook delivery failed: %s (see WooCommerce logs).', 'wc-order-webhook-seo' ),
					$event
				) );
			}
		}

		/**
		 * @return array<string,mixed>
		 */
		private function build_order_payload( \WC_Order $order, string $event, string $old_status ): array {
			$items = array();
			foreach ( $order->get_items() as $item ) {
				if ( ! $item instanceof \WC_Order_Item_Product ) {
					continue;
				}
				$product = $item->get_product();
				$items[] = array(
					'product_id' => $item->get_product_id(),
					'sku'        => $product ? $product->get_sku() : '',
					'name'       => $item->get_name(),
					'quantity'   => $item->get_quantity(),
					'total'      => wc_format_decimal( $item->get_total(), 2 ),
				);
			}

			$created = $order->get_date_created();

			return array(
				'event'     => $event,
				'timestamp' => gmdate( 'c' ),
				'site'      => array(
					'name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
					'url'  => home_url( '/' ),
				),
				'order'     => array(
					'id'                    => $order->get_id(),
					'number'                => $order->get_order_number(),
					'status'                => $order->get_status(),
					'previous_status'       => $old_status,
					'currency'              => $order->get_currency(),
					'total'                 => wc_format_decimal( $order->get_total(), 2 ),
					'payment_method'        => $order->get_payment_method(),
					'created_at'            => $created ? $created->date( 'c' ) : null,
					'delivery_notes_tax_id' => (string) $order->get_meta( self::META_NOTES ),
					'customer'              => array(
						'first_name' => $order->get_billing_first_name(),
						'last_name'  => $order->get_billing_last_name(),
						'email'      => $order->get_billing_email(),
						'country'    => $order->get_billing_country(),
					),
					'items'                 => $items,
				),
			);
		}

		/**
		 * POST a signed JSON payload.
		 *
		 * Headers sent:
		 *   X-Webhook-Event:     event name
		 *   X-Webhook-Delivery:  unique UUID
		 *   X-Webhook-Timestamp: unix timestamp (seconds)
		 *   X-Webhook-Signature: sha256=HMAC_SHA256( "{timestamp}.{body}", secret )
		 *
		 * @param array<string,mixed> $payload Payload.
		 */
		private function deliver( string $event, array $payload ): bool {
			$settings = self::get_settings();
			$url      = $settings['webhook_url'];
			$secret   = $settings['secret'];

			if ( '' === $url || '' === $secret ) {
				$this->log( 'warning', 'Webhook skipped: URL or secret not configured.' );
				return false;
			}

			$body = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( false === $body ) {
				$this->log( 'error', 'Webhook skipped: payload could not be JSON-encoded.' );
				return false;
			}

			$timestamp = (string) time();
			$signature = hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );

			$args = apply_filters(
				'wc_owse_webhook_args',
				array(
					'timeout'     => 8,
					'redirection' => 0,
					'blocking'    => true,
					'headers'     => array(
						'Content-Type'        => 'application/json; charset=utf-8',
						'User-Agent'          => 'WC-Order-Webhook-SEO/' . self::VERSION,
						'X-Webhook-Event'     => $event,
						'X-Webhook-Delivery'  => wp_generate_uuid4(),
						'X-Webhook-Timestamp' => $timestamp,
						'X-Webhook-Signature' => 'sha256=' . $signature,
					),
					'body'        => $body,
				),
				$event,
				$payload
			);

			$response = wp_remote_post( esc_url_raw( $url ), $args );

			if ( is_wp_error( $response ) ) {
				$this->log( 'error', sprintf( 'Webhook %s failed: %s', $event, $response->get_error_message() ) );
				return false;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				$this->log( 'error', sprintf( 'Webhook %s returned HTTP %d.', $event, $code ) );
				return false;
			}

			$this->log( 'info', sprintf( 'Webhook %s delivered (HTTP %d).', $event, $code ) );
			return true;
		}

		private function log( string $level, string $message ): void {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->log( $level, $message, array( 'source' => 'wc-order-webhook-seo' ) );
			}
		}

		/* ------------------------------------------------------------------
		 * Technical SEO
		 * ------------------------------------------------------------------ */

		private function seo_enabled(): bool {
			$settings = self::get_settings();
			return 'yes' === $settings['enable_seo'];
		}

		/** True when a dedicated SEO plugin already manages meta tags. */
		private function seo_plugin_active(): bool {
			foreach ( array( 'WPSEO_VERSION', 'RANK_MATH_VERSION', 'AIOSEO_VERSION', 'SEOPRESS_VERSION' ) as $constant ) {
				if ( defined( $constant ) ) {
					return true;
				}
			}
			return (bool) apply_filters( 'wc_owse_seo_plugin_active', false );
		}

		/** Avoid duplicate Product schema: replace WooCommerce's core output with ours. */
		public function maybe_replace_core_product_schema(): void {
			if ( ! $this->seo_enabled() || ! function_exists( 'is_product' ) || ! is_product() ) {
				return;
			}
			if ( ! apply_filters( 'wc_owse_replace_core_product_schema', true ) ) {
				return;
			}
			$wc = function_exists( 'WC' ) ? WC() : null;
			if ( $wc && isset( $wc->structured_data ) ) {
				remove_action( 'woocommerce_single_product_summary', array( $wc->structured_data, 'generate_product_data' ), 60 );
			}
		}

		/** Canonical + meta description safeguards (skipped when an SEO plugin is active). */
		public function output_seo_head(): void {
			if ( ! $this->seo_enabled() || $this->seo_plugin_active() || is_admin() ) {
				return;
			}

			$description = '';
			$canonical   = '';

			if ( function_exists( 'is_product' ) && is_product() ) {
				$product = wc_get_product( get_queried_object_id() );
				if ( $product instanceof \WC_Product ) {
					$description = $this->product_description( $product, 155 );
				}
				// Core already prints a clean permalink canonical for singular views.
			} elseif ( function_exists( 'is_product_category' ) && is_product_category() ) {
				$term = get_queried_object();
				if ( $term instanceof \WP_Term ) {
					$description = $this->trim_text( term_description( $term->term_id ), 155 );
					$canonical   = $this->term_canonical( $term );
				}
			}

			if ( '' !== $canonical ) {
				// Core does not print canonicals for taxonomy archives, so add ours.
				echo '<link rel="canonical" href="' . esc_url( $canonical ) . '">' . "\n";
			}
			if ( '' !== $description ) {
				echo '<meta name="description" content="' . esc_attr( $description ) . '">' . "\n";
			}
		}

		private function term_canonical( \WP_Term $term ): string {
			$link = get_term_link( $term );
			if ( is_wp_error( $link ) ) {
				return '';
			}
			$paged = (int) get_query_var( 'paged' );
			if ( $paged > 1 ) {
				$link = get_option( 'permalink_structure' )
					? trailingslashit( $link ) . user_trailingslashit( 'page/' . $paged, 'paged' )
					: add_query_arg( 'paged', $paged, $link );
			}
			return $link; // Query args such as ?orderby= or ?utm_* are intentionally dropped.
		}

		/** Output clean JSON-LD Product structured data on single product pages. */
		public function output_product_json_ld(): void {
			if ( ! $this->seo_enabled() || ! function_exists( 'is_product' ) || ! is_product() ) {
				return;
			}
			$product = wc_get_product( get_queried_object_id() );
			if ( ! $product instanceof \WC_Product ) {
				return;
			}
			$data = $this->build_product_schema( $product );
			$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
			if ( false === $json ) {
				return;
			}
			// JSON_HEX_TAG / JSON_HEX_AMP neutralise "</script>" and "&" in the data.
			echo '<script type="application/ld+json">' . $json . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		/**
		 * @return array<string,mixed>
		 */
		private function build_product_schema( \WC_Product $product ): array {
			$permalink = get_permalink( $product->get_id() );
			$schema    = array(
				'@context'    => 'https://schema.org',
				'@type'       => 'Product',
				'@id'         => $permalink . '#product',
				'name'        => wp_strip_all_tags( $product->get_name() ),
				'url'         => $permalink,
				'description' => $this->product_description( $product, 5000 ),
			);

			if ( $product->get_sku() ) {
				$schema['sku'] = $product->get_sku();
			}

			$image_id = $product->get_image_id();
			if ( $image_id ) {
				$image = wp_get_attachment_image_url( (int) $image_id, 'full' );
				if ( $image ) {
					$schema['image'] = array( $image );
				}
			}

			$currency     = get_woocommerce_currency();
			$availability = $product->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock';

			if ( $product instanceof \WC_Product_Variable ) {
				$min = (float) $product->get_variation_price( 'min', true );
				$max = (float) $product->get_variation_price( 'max', true );
				$schema['offers'] = array(
					'@type'         => 'AggregateOffer',
					'priceCurrency' => $currency,
					'lowPrice'      => wc_format_decimal( $min, wc_get_price_decimals() ),
					'highPrice'     => wc_format_decimal( $max, wc_get_price_decimals() ),
					'offerCount'    => count( $product->get_children() ),
					'availability'  => $availability,
					'url'           => $permalink,
				);
			} else {
				$schema['offers'] = array(
					'@type'         => 'Offer',
					'price'         => wc_format_decimal( wc_get_price_to_display( $product ), wc_get_price_decimals() ),
					'priceCurrency' => $currency,
					'availability'  => $availability,
					'itemCondition' => 'https://schema.org/NewCondition',
					'url'           => $permalink,
				);
			}

			if ( $product->get_review_count() > 0 && (float) $product->get_average_rating() > 0 ) {
				$schema['aggregateRating'] = array(
					'@type'       => 'AggregateRating',
					'ratingValue' => wc_format_decimal( $product->get_average_rating(), 2 ),
					'reviewCount' => (int) $product->get_review_count(),
				);
			}

			/**
			 * Filter the Product JSON-LD array (e.g. to add brand or GTIN).
			 *
			 * @param array       $schema  Schema array.
			 * @param \WC_Product $product Product.
			 */
			return (array) apply_filters( 'wc_owse_product_schema', $schema, $product );
		}

		private function product_description( \WC_Product $product, int $limit ): string {
			$text = $product->get_short_description();
			if ( '' === trim( wp_strip_all_tags( $text ) ) ) {
				$text = $product->get_description();
			}
			return $this->trim_text( $text, $limit );
		}

		private function trim_text( string $html, int $limit ): string {
			$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( $html ) ) ) ?? '' );
			if ( mb_strlen( $text ) <= $limit ) {
				return $text;
			}
			return rtrim( mb_substr( $text, 0, $limit - 1 ), " \t\n\r,.;:-" ) . '…';
		}
	}

endif;

WC_Order_Webhook_SEO::instance();
