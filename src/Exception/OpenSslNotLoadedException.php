<?php

namespace Pay4AllForMypos\Exception;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Thrown by Cipher when the PHP OpenSSL extension is not loaded. Callers
 * (ConfigPage::set_pack / get_pack) turn this into a merchant-facing
 * notice on the settings page so the store owner can ask their host to
 * enable it instead of hitting a fatal error mid-checkout.
 */
class OpenSslNotLoadedException extends \RuntimeException {}
