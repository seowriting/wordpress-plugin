<?php
// The names differ from those of the versions up to 1.17.0 on purpose: an old copy of the plugin in a folder with another name
// loads its own utils.php when WordPress deletes it, and the same names stopped that with "Cannot redeclare"

/**
 * @return WP_Filesystem_Base
 */
function seowriting_util_get_filesystem()
{
    static $filesystem = null;

    if (is_null($filesystem)) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
        global $wp_filesystem;
        $filesystem = $wp_filesystem;
    }

    return $filesystem;
}

function seowriting_util_add_file_to_zip($dir, $zip, $rootPath = '')
{
    $files = scandir($dir);
    if (!is_array($files)) {
        return;
    }
    foreach ($files as $file) {
        if ($file == '.' || $file == '..') {
            continue;
        }
        $filePath = $dir . '/' . $file;
        $zipPath = $rootPath ? $rootPath . '/' . $file : $file;
        if (is_dir($filePath)) {
            $zip->addEmptyDir($zipPath);
            seowriting_util_add_file_to_zip($filePath, $zip, $zipPath);
        } else {
            $zip->addFile($filePath, $zipPath);
        }
    }
}

function seowriting_util_delete_dir($dirPath)
{
    if (!is_dir($dirPath)) {
        throw new InvalidArgumentException(esc_html($dirPath) . " must be a directory");
    }
    if (substr($dirPath, strlen($dirPath) - 1, 1) != '/') {
        $dirPath .= '/';
    }
    $files = glob($dirPath . '*', GLOB_MARK);
    if (is_array($files)) {
        foreach ($files as $file) {
            if (is_dir($file)) {
                seowriting_util_delete_dir($file);
            } else {
                wp_delete_file($file);
            }
        }
    }
    $fs = seowriting_util_get_filesystem();
    $fs->rmdir($dirPath);
}

/**
 * @param $payload
 * @return string
 */
function seowriting_util_escape($payload)
{
    return esc_html(sanitize_text_field($payload));
}

/**
 * @param $payload mixed
 * @return string
 */
function seowriting_util_json_encode_unescaped($payload)
{
    return (string)@json_encode($payload, JSON_UNESCAPED_UNICODE);
}
