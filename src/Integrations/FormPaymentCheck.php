<?php

namespace Pay4AllForMypos\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * « Vérifier le paiement myPOS » button on the Pay4All Form order screen —
 * counterpart of Pay4All for Stripe's « Vérifier le paiement Stripe ».
 *
 * Asks myPOS (IPCGetPaymentStatus) about every payment attempt recorded on
 * the order and :
 *   - marks the order paid when myPOS confirms a payment whose
 *     notification never reached the site ;
 *   - on an order already marked paid without a myPOS transaction
 *     reference, only stores that reference (needed for a refund) and
 *     leaves the order status untouched ;
 *   - otherwise just reports what myPOS says (pending / not paid).
 */
final class FormPaymentCheck
{
    public const ACTION = 'pay4all_for_mypos_form_check';
    public const NONCE  = 'pay4all_for_mypos_form_check_nonce';

    public static function register() : void
    {
        add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle_check' ] );
    }

    /**
     * Shown on unpaid orders, and on paid orders missing the myPOS
     * transaction reference (refund impossible without it).
     */
    public static function should_show( int $order_id, string $payment_state ) : bool
    {
        if ( in_array( $payment_state, [ 'partially_refunded', 'refunded' ], true ) ) {
            return false;
        }
        if ( $payment_state === 'paid' ) {
            return (string) get_post_meta( $order_id, Pay4AllForm::META_TRNREF, true ) === '';
        }
        return true;
    }

    /**
     * Box rendered by FormOrderRefund at the top of the myPOS card, above
     * the « Demande de paiement » box.
     */
    public static function render_box( int $order_id, string $payment_state ) : void
    {
        if ( ! self::should_show( $order_id, $payment_state ) ) {
            return;
        }
        $url = self::check_url( $order_id );
        ?>
        <div style="background:#f6f7f7;border:1px solid #dcdcde;padding:10px;margin-bottom:12px;border-radius:4px;">
            <p style="margin-top:0;">
                <strong><?php esc_html_e( 'myPOS status not synchronized', 'pay4all-for-mypos' ); ?></strong>
            </p>
            <p style="margin:0 0 10px;color:#555;font-size:.9em;">
                <?php esc_html_e( 'Click below to query myPOS and update the payment status and transaction reference (required for an automatic refund).', 'pay4all-for-mypos' ); ?>
            </p>
            <a href="<?php echo esc_url( $url ); ?>"
               class="button button-secondary"
               style="display:block;width:100%;text-align:center;box-sizing:border-box;">
                <?php FormOrderRefund::the_icon( 'refresh', 'spin' ); esc_html_e( 'Check the myPOS payment', 'pay4all-for-mypos' ); ?>
            </a>
        </div>
        <?php
    }

    /**
     * Button alone (no box), for the « Livraison & Paiement » card. The
     * caller checks should_show() first.
     */
    public static function render_button( int $order_id ) : void
    {
        ?>
        <a href="<?php echo esc_url( self::check_url( $order_id ) ); ?>" class="button button-secondary">
            <?php FormOrderRefund::the_icon( 'refresh', 'spin' ); esc_html_e( 'Check the myPOS payment', 'pay4all-for-mypos' ); ?>
        </a>
        <?php
    }

    /** Nonced admin-post link of the « Vérifier le paiement myPOS » button. */
    private static function check_url( int $order_id ) : string
    {
        return wp_nonce_url(
            add_query_arg(
                [
                    'action'   => self::ACTION,
                    'order_id' => $order_id,
                ],
                admin_url( 'admin-post.php' )
            ),
            self::NONCE
        );
    }

    /**
     * admin-post handler of the « Vérifier le paiement myPOS » link.
     */
    public static function handle_check() : void
    {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Permission denied.', 'pay4all-for-mypos' ), 403 );
        }
        $nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['_wpnonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
            wp_die( esc_html__( 'Invalid nonce.', 'pay4all-for-mypos' ), 400 );
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above.
        $order_id = isset( $_REQUEST['order_id'] ) ? (int) $_REQUEST['order_id'] : 0;
        $order    = $order_id > 0 ? get_post( $order_id ) : null;
        if ( ! $order || $order->post_type !== \Pay4All\Form\PostTypes::ORDER ) {
            wp_die( esc_html__( 'Order not found.', 'pay4all-for-mypos' ), 404 );
        }

        $payment = \Pay4All\Form\Domain\Order::payment( $order_id );
        $state   = (string) ( $payment['status'] ?? '' );
        if ( (string) ( $payment['method'] ?? '' ) !== Pay4AllForm::METHOD_KEY || ! self::should_show( $order_id, $state ) ) {
            FormOrderRefund::flash_notice( 'error', __( 'This order cannot be checked (not a myPOS order, or already refunded).', 'pay4all-for-mypos' ) );
            FormOrderRefund::redirect_back( $order_id );
        }

        $res = Pay4AllForm::query_remote_payment( $order_id );

        // Trace exactly what myPOS answered for each attempt, so the
        // merchant can compare with the myPOS merchant portal.
        if ( $res['details'] !== [] ) {
            FormOrderRefund::add_admin_note( $order_id, sprintf(
                /* translators: %s = one entry per payment attempt : myPOS OrderID → status (amount, IPC_Trnref) */
                __( 'myPOS payment check: %s', 'pay4all-for-mypos' ),
                Pay4AllForm::format_check_details( $res['details'] )
            ) );
        }

        switch ( $res['state'] ) {
            case 'paid':
                /* translators: 1: myPOS OrderID of the paid attempt, 2: myPOS IPC_Trnref */
                $found = sprintf( __( 'myPOS OrderID %1$s, IPC_Trnref %2$s', 'pay4all-for-mypos' ), $res['ipc_order_id'], $res['trnref'] !== '' ? $res['trnref'] : '-' );
                if ( $state === 'paid' ) {
                    // Already paid on the site : only backfill the reference,
                    // never touch the status the merchant may have changed.
                    if ( $res['trnref'] !== '' ) {
                        update_post_meta( $order_id, Pay4AllForm::META_TRNREF, $res['trnref'] );
                    }
                    FormOrderRefund::flash_notice( 'success', sprintf(
                        /* translators: %s = myPOS OrderID + IPC_Trnref */
                        __( 'myPOS confirms the payment (%s). The transaction reference has been saved on the order.', 'pay4all-for-mypos' ),
                        $found
                    ) );
                } else {
                    Pay4AllForm::mark_paid( $order_id, $res['trnref'], __( 'Manual check', 'pay4all-for-mypos' ) );
                    FormOrderRefund::flash_notice( 'success', sprintf(
                        /* translators: %s = myPOS OrderID + IPC_Trnref */
                        __( 'myPOS payment confirmed (%s), the order is marked as paid.', 'pay4all-for-mypos' ),
                        $found
                    ) );
                }
                break;
            case 'pending':
                FormOrderRefund::flash_notice( 'warning', __( 'A myPOS payment is in progress for this order (not confirmed yet). Check again in a few minutes.', 'pay4all-for-mypos' ) );
                break;
            case 'unpaid':
                FormOrderRefund::flash_notice( 'warning', __( 'myPOS reports no completed payment for this order. Nothing to update.', 'pay4all-for-mypos' ) );
                break;
            case 'unknown':
                FormOrderRefund::flash_notice( 'warning', __( 'This order predates the automatic payment check and cannot be checked here. Check it in the myPOS merchant portal.', 'pay4all-for-mypos' ) );
                break;
            default:
                FormOrderRefund::flash_notice( 'error', __( 'Unable to check the payment with myPOS. Please try again.', 'pay4all-for-mypos' ) );
                break;
        }
        FormOrderRefund::redirect_back( $order_id );
    }
}
