<?php

namespace Pay4AllForMypos\Exception;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Thrown by Cipher when LOGGED_IN_KEY or LOGGED_IN_SALT is missing from
 * wp-config.php. WordPress ships these constants in every default install,
 * so a merchant only hits this on hardened setups that removed the keys.
 */
class PropertiesNotSetException extends \RuntimeException {}
