<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

// Copy this file to pricing.php to update product prices every day. See "Automatic prices" in the README.
return [
    'enabled' => false,
    // Percentage added to the cost of the server and its IPv4 address.
    'margin' => 10,
    // A price that would move by more than this percentage is kept, and you get an email.
    'max_change' => 25,
    // true if Hetzner charges you VAT that you cannot reclaim.
    'include_vat' => false,
];
