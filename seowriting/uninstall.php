<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// another copy of the plugin, in a folder with another name, is on and works with the same options: they are not touched
foreach ((array)get_option('active_plugins', []) as $seowritingCopy) {
    if (is_string($seowritingCopy) && (basename($seowritingCopy) === 'seowriting.php') && ($seowritingCopy !== WP_UNINSTALL_PLUGIN)) {
        return;
    }
}

include_once(__DIR__ . '/seowriting.php');
SEOWriting::i()->deactivate();

// the rows of the operations with a key (the copies of posts kept for an undo) and their marks on posts (1.17.0)
global $wpdb;
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('seowriting_op_') . '%'));
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", '_seowriting_op'));
