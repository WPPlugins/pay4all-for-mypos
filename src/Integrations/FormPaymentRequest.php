<?php

namespace Pay4AllForMypos\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * « Demande de paiement » for Pay4All Form orders paid with myPOS whose
 * payment did not go through (failed, cancelled, abandoned). Same flow as
 * Pay4All for Stripe :
 *
 *   1. The merchant clicks « Envoyer une demande de paiement » on the order
 *      screen (box at the top of the « Paiement myPOS » card).
 *   2. The customer receives Pay4All Form's « Demande de paiement » e-mail
 *      with a « Payer ma commande » button pointing at
 *        /wp-admin/admin-post.php?action=pay4all_for_mypos_form_pay&order=<id>&token=<secret>
 *   3. Each click builds a FRESH signed IPCPurchase (new myPOS OrderID) and
 *      renders the usual « Redirecting to myPOS... » auto-submit page, so the
 *      e-mailed link stays valid until the order is paid. The usual notify /
 *      cancel callbacks then settle the order.
 */
final class FormPaymentRequest
{
    public const ACTION_SEND = 'pay4all_for_mypos_form_payment_request';
    public const NONCE_SEND  = 'pay4all_for_mypos_form_payment_request_nonce';
    public const ACTION_PAY  = 'pay4all_for_mypos_form_pay';

    /** Secret embedded in the e-mailed payment link. */
    public const META_TOKEN = '_pay4all_for_mypos_pay_token';

    /** History of sent requests : [ [ 'at' => ts, 'to' => email, 'by' => user_id ], … ] */
    public const META_SENT = '_pay4all_for_mypos_pay_requests';

    /** Payment statuses for which the order still has to be paid. */
    private const PAYABLE_STATES = [ '', 'unpaid', 'pending', 'failed', 'cancelled' ];

    public static function register() : void
    {
        add_action( 'admin_post_' . self::ACTION_SEND, [ self::class, 'handle_send' ] );
        // Public link opened from the customer's e-mail (logged out or not).
        add_action( 'admin_post_' . self::ACTION_PAY,        [ self::class, 'handle_pay' ] );
        add_action( 'admin_post_nopriv_' . self::ACTION_PAY, [ self::class, 'handle_pay' ] );
        // Shared with Pay4All Pro's ticket page (« Billet non payé »).
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- shared Pay4All hook names.
        add_filter( 'p4all_payment_request_available', [ self::class, 'filter_available' ], 10, 2 );
        add_filter( 'p4all_send_payment_request',      [ self::class, 'filter_send' ], 10, 3 );
        add_filter( 'p4all_payment_request_last_sent', [ self::class, 'filter_last_sent' ], 10, 2 );
        // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
    }

    public static function is_eligible( int $order_id, string $payment_state ) : bool
    {
        if ( ! in_array( $payment_state, self::PAYABLE_STATES, true ) ) {
            return false;
        }
        $totals = \Pay4All\Form\Domain\Order::totals( $order_id );
        return (float) ( $totals['total'] ?? 0 ) > 0;
    }

    /**
     * Box rendered by FormOrderRefund at the top of the myPOS card.
     */
    public static function render_box( int $order_id, string $payment_state ) : void
    {
        if ( ! self::is_eligible( $order_id, $payment_state ) ) {
            return;
        }

        $customer  = \Pay4All\Form\Domain\Order::customer( $order_id );
        $email     = (string) ( $customer['email'] ?? '' );
        $sent      = self::get_sent( $order_id );
        $last      = $sent !== [] ? $sent[ count( $sent ) - 1 ] : null;
        $mailer_ok = method_exists( '\\Pay4All\\Form\\Services\\Mailer', 'send_customer_payment_request' );
        ?>
        <div style="background:#f6f7f7;border:1px solid #dcdcde;padding:10px;margin-bottom:12px;border-radius:4px;">
            <p style="margin-top:0;">
                <strong><?php esc_html_e( 'Payment request', 'pay4all-for-mypos' ); ?></strong>
            </p>
            <p style="margin:0 0 10px;color:#555;font-size:.9em;">
                <?php esc_html_e( 'Sends the customer an e-mail with a secure myPOS payment link. The link stays valid until the order is paid.', 'pay4all-for-mypos' ); ?>
            </p>
            <?php if ( $last !== null ) : ?>
                <p style="margin:0 0 10px;font-size:.9em;">
                    <?php
                    printf(
                        /* translators: 1: date and time, 2: e-mail address, 3: number of requests sent */
                        esc_html__( 'Last request sent on %1$s to %2$s (%3$d in total).', 'pay4all-for-mypos' ),
                        esc_html( wp_date( 'd.m.Y H:i', (int) ( $last['at'] ?? 0 ) ) ),
                        esc_html( (string) ( $last['to'] ?? '' ) ),
                        (int) count( $sent )
                    );
                    ?>
                </p>
            <?php endif; ?>
            <?php if ( ! $mailer_ok ) : ?>
                <p class="description" style="color:#a00;margin:0;">
                    <?php esc_html_e( 'Update Pay4All Form (3.2.8 or later) to send payment requests.', 'pay4all-for-mypos' ); ?>
                </p>
            <?php elseif ( ! is_email( $email ) ) : ?>
                <p class="description" style="color:#a00;margin:0;">
                    <?php esc_html_e( 'No valid e-mail address on this order.', 'pay4all-for-mypos' ); ?>
                </p>
            <?php else :
                // Plain nonced link : the order screen sits inside WP's
                // <form id="post">, so no nested form here.
                ?>
                <a href="<?php echo esc_url( self::send_url( $order_id ) ); ?>"
                   class="button button-primary"
                   style="display:block;width:100%;text-align:center;box-sizing:border-box;"
                   onclick="return confirm('<?php echo esc_js( self::confirm_message( $email ) ); ?>');">
                    <?php FormOrderRefund::the_icon( 'mail', 'swap' ); esc_html_e( 'Send a payment request', 'pay4all-for-mypos' ); ?>
                </a>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Whether the request can be sent from the order screen right now
     * (eligible order, Pay4All Form mailer available, valid e-mail).
     */
    public static function can_send( int $order_id, string $payment_state ) : bool
    {
        if ( ! self::is_eligible( $order_id, $payment_state ) ) {
            return false;
        }
        if ( ! method_exists( '\\Pay4All\\Form\\Services\\Mailer', 'send_customer_payment_request' ) ) {
            return false;
        }
        $customer = \Pay4All\Form\Domain\Order::customer( $order_id );
        return (bool) is_email( (string) ( $customer['email'] ?? '' ) );
    }

    /**
     * Button alone (no box), for the « Livraison & Paiement » card. The
     * caller checks can_send() first.
     */
    public static function render_button( int $order_id ) : void
    {
        $customer = \Pay4All\Form\Domain\Order::customer( $order_id );
        $email    = (string) ( $customer['email'] ?? '' );
        $last     = self::last_sent_at( $order_id );
        ?>
        <a href="<?php echo esc_url( self::send_url( $order_id ) ); ?>"
           class="button button-primary"
           <?php echo $last > 0 ? 'style="line-height:1.4;padding-top:4px;padding-bottom:4px;"' : ''; ?>
           onclick="return confirm('<?php echo esc_js( self::confirm_message( $email ) ); ?>');">
            <?php FormOrderRefund::the_icon( 'mail', 'swap' ); esc_html_e( 'Send a payment request', 'pay4all-for-mypos' ); ?>
            <?php if ( $last > 0 ) : ?>
                <br><small>
                    <?php
                    /* translators: %s = date and time of the last payment request */
                    printf( esc_html__( 'Last request: %s', 'pay4all-for-mypos' ), esc_html( wp_date( 'd.m.Y H:i', $last ) ) );
                    ?>
                </small>
            <?php endif; ?>
        </a>
        <?php
    }

    /** Timestamp of the last request sent for this order, 0 if none. */
    public static function last_sent_at( int $order_id ) : int
    {
        $sent = self::get_sent( $order_id );
        $last = $sent !== [] ? $sent[ count( $sent ) - 1 ] : null;
        return is_array( $last ) ? (int) ( $last['at'] ?? 0 ) : 0;
    }

    /**
     * `p4all_payment_request_last_sent` filter : date of the last request
     * for a myPOS order (Pay4All Pro shows it on its « Demander le
     * paiement » buttons).
     *
     * @param mixed $ts
     */
    public static function filter_last_sent( $ts, $order_id ) : int
    {
        $ts      = (int) $ts;
        $payment = \Pay4All\Form\Domain\Order::payment( (int) $order_id );
        if ( (string) ( $payment['method'] ?? '' ) !== Pay4AllForm::METHOD_KEY ) {
            return $ts;
        }
        return max( $ts, self::last_sent_at( (int) $order_id ) );
    }

    /** Nonced admin-post link of the « Envoyer une demande de paiement » button. */
    private static function send_url( int $order_id ) : string
    {
        return wp_nonce_url(
            add_query_arg(
                [
                    'action'   => self::ACTION_SEND,
                    'order_id' => $order_id,
                ],
                admin_url( 'admin-post.php' )
            ),
            self::NONCE_SEND
        );
    }

    private static function confirm_message( string $email ) : string
    {
        return sprintf(
            /* translators: %s = customer e-mail address */
            __( 'Send a payment request to %s?', 'pay4all-for-mypos' ),
            $email
        );
    }

    /**
     * admin-post handler of the « Envoyer une demande de paiement » link.
     */
    public static function handle_send() : void
    {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Permission denied.', 'pay4all-for-mypos' ), 403 );
        }
        $nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['_wpnonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, self::NONCE_SEND ) ) {
            wp_die( esc_html__( 'Invalid nonce.', 'pay4all-for-mypos' ), 400 );
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above.
        $order_id = isset( $_REQUEST['order_id'] ) ? (int) $_REQUEST['order_id'] : 0;
        $order    = $order_id > 0 ? get_post( $order_id ) : null;
        if ( ! $order || $order->post_type !== \Pay4All\Form\PostTypes::ORDER ) {
            wp_die( esc_html__( 'Order not found.', 'pay4all-for-mypos' ), 404 );
        }

        $r = self::send( $order_id, 'admin' );
        $messages = [
            'not_eligible' => __( 'This order cannot receive a payment request (already paid, refunded or not a myPOS order).', 'pay4all-for-mypos' ),
            'no_mailer'    => __( 'Update Pay4All Form (3.2.8 or later) to send payment requests.', 'pay4all-for-mypos' ),
            'no_email'     => __( 'No valid e-mail address on this order.', 'pay4all-for-mypos' ),
            'pending'      => __( 'A myPOS payment is in progress for this order. No request was sent, try again in a few minutes.', 'pay4all-for-mypos' ),
            'check_error'  => __( 'Unable to check the payment with myPOS. No request was sent, please try again.', 'pay4all-for-mypos' ),
            'mail_failed'  => __( 'The payment request could not be sent - check the e-mail (SMTP) configuration.', 'pay4all-for-mypos' ),
        ];
        if ( $r['code'] === 'sent' ) {
            FormOrderRefund::flash_notice( 'success', sprintf(
                /* translators: %s = customer e-mail address */
                __( 'Payment request sent to %s.', 'pay4all-for-mypos' ),
                $r['email']
            ) );
        } elseif ( $r['code'] === 'sent_unverified' ) {
            // Order placed before attempts were recorded : myPOS could not
            // be asked. Sent anyway, with a warning.
            FormOrderRefund::flash_notice( 'warning', sprintf(
                /* translators: %s = customer e-mail address */
                __( 'Payment request sent to %s. Warning: this order predates the automatic payment check, so it could not be checked with myPOS - make sure in the myPOS merchant portal that it was not already paid.', 'pay4all-for-mypos' ),
                $r['email']
            ) );
        } elseif ( $r['code'] === 'already_paid' ) {
            FormOrderRefund::flash_notice( 'success', __( 'The payment had already been made: the order is now marked as paid and no request was sent.', 'pay4all-for-mypos' ) );
        } else {
            FormOrderRefund::flash_notice( 'error', $messages[ $r['code'] ] ?? $messages['not_eligible'] );
        }
        FormOrderRefund::redirect_back( $order_id );
    }

    /**
     * Sends the « Demande de paiement » e-mail for the order — shared by the
     * order screen button and by Pay4All Pro's ticket page (through the
     * `p4all_send_payment_request` filter). The recipient is always the
     * e-mail stored on the order ; nothing comes from the caller but the
     * order id. Asks myPOS first so a payment already made is never
     * requested again.
     *
     * @param string $source 'admin' (order screen) or 'ticket' (ticket scan page).
     * @return array{code:string, email:string} code : sent | sent_unverified |
     *         already_paid | pending | not_eligible | no_mailer | no_email | check_error | mail_failed
     */
    public static function send( int $order_id, string $source = 'admin' ) : array
    {
        $res = static function ( string $code, string $email = '' ) : array {
            return [ 'code' => $code, 'email' => $email ];
        };

        $payment = \Pay4All\Form\Domain\Order::payment( $order_id );
        if ( (string) ( $payment['method'] ?? '' ) !== Pay4AllForm::METHOD_KEY
             || ! self::is_eligible( $order_id, (string) ( $payment['status'] ?? '' ) ) ) {
            return $res( 'not_eligible' );
        }
        if ( ! method_exists( '\\Pay4All\\Form\\Services\\Mailer', 'send_customer_payment_request' ) ) {
            return $res( 'no_mailer' );
        }

        $customer = \Pay4All\Form\Domain\Order::customer( $order_id );
        $email    = (string) ( $customer['email'] ?? '' );
        if ( ! is_email( $email ) ) {
            return $res( 'no_email' );
        }

        // Ask myPOS first : a payment whose notification never reached the
        // site must not be requested a second time.
        $check = Pay4AllForm::check_remote_payment( $order_id );
        switch ( $check ) {
            case 'paid':
                return $res( 'already_paid', $email );
            case 'pending':
                return $res( 'pending', $email );
            case 'error':
                return $res( 'check_error', $email );
        }

        if ( ! \Pay4All\Form\Services\Mailer::send_customer_payment_request( $order_id, self::payment_url( $order_id ) ) ) {
            return $res( 'mail_failed', $email );
        }

        $sent   = self::get_sent( $order_id );
        $sent[] = [ 'at' => time(), 'to' => $email, 'by' => get_current_user_id(), 'source' => $source ];
        update_post_meta( $order_id, self::META_SENT, $sent );

        FormOrderRefund::add_admin_note( $order_id, $source === 'ticket'
            ? sprintf(
                /* translators: %s = customer e-mail address */
                __( 'myPOS payment request sent to %s from the ticket scan page.', 'pay4all-for-mypos' ),
                $email
            )
            : sprintf(
                /* translators: %s = customer e-mail address */
                __( 'myPOS payment request sent to %s.', 'pay4all-for-mypos' ),
                $email
            ) );
        return $res( $check === 'unknown' ? 'sent_unverified' : 'sent', $email );
    }

    /**
     * `p4all_payment_request_available` filter : true when this order can
     * get a myPOS payment request (lets Pay4All Pro show its link).
     *
     * @param mixed $available
     */
    public static function filter_available( $available, $order_id ) : bool
    {
        if ( $available ) { return true; }
        $order_id = (int) $order_id;
        $payment  = \Pay4All\Form\Domain\Order::payment( $order_id );
        if ( (string) ( $payment['method'] ?? '' ) !== Pay4AllForm::METHOD_KEY ) { return false; }
        $customer = \Pay4All\Form\Domain\Order::customer( $order_id );
        return self::is_eligible( $order_id, (string) ( $payment['status'] ?? '' ) )
            && method_exists( '\\Pay4All\\Form\\Services\\Mailer', 'send_customer_payment_request' )
            && is_email( (string) ( $customer['email'] ?? '' ) );
    }

    /**
     * `p4all_send_payment_request` filter : sends the request when the
     * order was paid (or attempted) with myPOS ; leaves other orders to
     * the other payment plugins.
     *
     * @param mixed $result null until a payment plugin handled the order.
     */
    public static function filter_send( $result, $order_id, $source = 'ticket' )
    {
        if ( is_array( $result ) ) { return $result; }
        $payment = \Pay4All\Form\Domain\Order::payment( (int) $order_id );
        if ( (string) ( $payment['method'] ?? '' ) !== Pay4AllForm::METHOD_KEY ) { return $result; }
        return self::send( (int) $order_id, (string) $source );
    }

    /**
     * Public link opened from the e-mail : checks the token, then renders
     * the auto-submit page to myPOS with a freshly signed payload (or sends
     * the customer to the thank-you page when the order is already paid).
     */
    public static function handle_pay() : void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- public e-mailed link, protected by the per-order secret token below.
        $order_id = isset( $_GET['order'] ) ? (int) $_GET['order'] : 0;
        $token    = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['token'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $post     = $order_id > 0 ? get_post( $order_id ) : null;
        $expected = $order_id > 0 ? (string) get_post_meta( $order_id, self::META_TOKEN, true ) : '';
        if ( ! $post
             || $post->post_type !== \Pay4All\Form\PostTypes::ORDER
             || $expected === ''
             || ! hash_equals( $expected, $token ) ) {
            wp_safe_redirect( home_url( '/' ) );
            exit;
        }

        $payment = \Pay4All\Form\Domain\Order::payment( $order_id );
        $state   = (string) ( $payment['status'] ?? '' );

        // Already paid (or refunded since) : nothing to pay any more.
        if ( in_array( $state, [ 'paid', 'partially_refunded', 'refunded' ], true ) ) {
            wp_safe_redirect( Pay4AllForm::get_return_url( $order_id, 'ok' ) );
            exit;
        }
        if ( ! self::is_eligible( $order_id, $state ) ) {
            wp_safe_redirect( home_url( '/' ) );
            exit;
        }

        // A previous attempt may have been paid without the notification
        // reaching the site : never charge twice. If myPOS can't be asked,
        // don't start a new payment.
        $check = Pay4AllForm::check_remote_payment( $order_id );
        if ( $check === 'paid' ) {
            wp_safe_redirect( Pay4AllForm::get_return_url( $order_id, 'ok' ) );
            exit;
        }

        $payload = $check === 'error'
            ? [ 'ok' => false, 'code' => 'mypos_unreachable', 'fields' => [], 'url' => '', 'mode' => '' ]
            : Pay4AllForm::build_payload( $order_id );
        if ( ! $payload['ok'] ) {
            FormOrderRefund::add_admin_note( $order_id, sprintf(
                /* translators: %s = internal error code */
                __( 'Payment request: unable to prepare the myPOS payment (%s).', 'pay4all-for-mypos' ),
                $payload['code']
            ) );
            wp_die(
                esc_html__( 'The payment cannot be started at the moment. Please try again later or contact us.', 'pay4all-for-mypos' ),
                esc_html__( 'Payment unavailable', 'pay4all-for-mypos' ),
                [ 'response' => 503 ]
            );
        }

        Pay4AllForm::start_attempt( $order_id, $payload['mode'], (string) ( $payload['fields']['OrderID'] ?? '' ) );
        Pay4AllForm::render_autosubmit_page( $payload['url'], $payload['fields'] );
    }

    /**
     * E-mailed payment link. The token is created once and reused, so every
     * request sent for the same order carries the same link.
     */
    public static function payment_url( int $order_id ) : string
    {
        $token = (string) get_post_meta( $order_id, self::META_TOKEN, true );
        if ( $token === '' ) {
            $token = wp_generate_password( 32, false, false );
            update_post_meta( $order_id, self::META_TOKEN, $token );
        }
        return add_query_arg(
            [
                'action' => self::ACTION_PAY,
                'order'  => $order_id,
                'token'  => $token,
            ],
            admin_url( 'admin-post.php' )
        );
    }

    /**
     * @return array<int,array{at:int,to:string,by:int}>
     */
    private static function get_sent( int $order_id ) : array
    {
        $raw = get_post_meta( $order_id, self::META_SENT, true );
        return is_array( $raw ) ? array_values( $raw ) : [];
    }
}
