<?php

/**
 * Copyright (c) 2025 BAU Software s.r.o., Czechia. All rights reserved.
 *
 * This file is part of the Software licensed under the
 * END-USER LICENSE AGREEMENT (EULA)
 *
 * License Summary:
 * - Source is available for review, testing, debugging, and evaluation.
 * - Distribution of the Software or source code is prohibited.
 * - Modifications are allowed only for internal testing/debugging,
 *   not for production or deployment.
 *
 * The full license text can be found in the LICENSE file
 * distributed with this source code.
 *
 * Unauthorized distribution, modification, or production use of
 * this Software is strictly prohibited.
 */

if (!defined("ABSPATH")) exit;

class AltchaPluginUpdater
{
  private $username = "altcha-org";
  private $repository = "altcha-wordpress-next";
  private $release_asset = "altcha.zip";
  private $plugin_file = null;
  private $plugin_slug = null;
  private $authorize_token = null;
  private $cache_key = "altcha_github_release";
  private $cache_ttl = HOUR_IN_SECONDS;

  public function __construct(string $plugin_file, string|null $token = null)
  {
    $this->plugin_file = $plugin_file;
    $this->plugin_slug = plugin_basename($plugin_file);
    $this->authorize_token = $token;
    add_filter("pre_set_site_transient_update_plugins", array($this, "check_github_updates"));
    add_filter("upgrader_post_install", array($this, "post_install"), 10, 3);
    add_filter("http_request_args", array($this, "exclude_from_wporg"), 10, 2);
  }

  public function check_github_updates($transient)
  {
    if (!is_object($transient)) {
      return $transient;
    }

    if (!isset($transient->checked) || !is_array($transient->checked)) {
      return $transient;
    }

    if (!isset($transient->checked[$this->plugin_slug])) {
      return $transient;
    }

    $github_data = $this->get_github_data();


    if (is_array($github_data) && !empty($github_data["tag_name"])) {
      $tag = $github_data["tag_name"];
      $new_version = preg_replace("/^v/", "", $tag);
      if (version_compare($transient->checked[$this->plugin_slug], $new_version, "<")) {
        $plugin_data = array(
          "new_version" => $new_version,
          "url" => $github_data["html_url"],
          // Prefer the packaged release asset; fall back to the tag's source archive if it is missing
          "package" => !empty($github_data["package"])
            ? $github_data["package"]
            : "https://codeload.github.com/{$this->username}/{$this->repository}/zip/refs/tags/{$tag}",
        );

        if ($this->authorize_token) {
          $plugin_data["package"] = add_query_arg("access_token", $this->authorize_token, $plugin_data["package"]);
        }
        $obj = new stdClass();
        $obj->slug = dirname($this->plugin_slug);
        $obj->new_version = $plugin_data["new_version"];
        $obj->url = $plugin_data["url"];
        $obj->package = $plugin_data["package"];
        $obj->plugin = $this->plugin_slug;
        $transient->response[$this->plugin_slug] = $obj;
      } else {
        unset($transient->response[$this->plugin_slug]);
      }
    }
    return $transient;
  }

  private function get_github_data()
  {
    $cached = get_site_transient($this->cache_key);
    if (is_array($cached)) {
      return $cached;
    }
    $url = "https://api.github.com/repos/{$this->username}/{$this->repository}/releases/latest";
    $args = array(
      "headers" => array(
        "User-Agent" => "WordPress-Plugin-Updater"
      )
    );
    if ($this->authorize_token) {
      $args["headers"]["Authorization"] = "Bearer {$this->authorize_token}";
    }
    $response = wp_remote_get($url, $args);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
      return false;
    }
    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($data) || empty($data["tag_name"])) {
      return false;
    }
    $package = "";
    foreach ($data["assets"] ?? array() as $asset) {
      if (($asset["name"] ?? "") === $this->release_asset && !empty($asset["browser_download_url"])) {
        $package = $asset["browser_download_url"];
        break;
      }
    }
    $release = array(
      "tag_name" => $data["tag_name"],
      "html_url" => $data["html_url"] ?? "",
      "package" => $package,
    );
    set_site_transient($this->cache_key, $release, $this->cache_ttl);
    return $release;
  }

  public function post_install($response, $hook_extra, $result)
  {
    if (!isset($hook_extra['plugin']) || $hook_extra['plugin'] !== $this->plugin_slug) {
      return $result;
    }

    global $wp_filesystem;
    $install_directory = plugin_dir_path($this->plugin_file);
    $wp_filesystem->move($result["destination"], $install_directory);
    $result["destination"] = $install_directory;
    if (is_plugin_active($this->plugin_slug)) {
      activate_plugin($this->plugin_slug);
    }
    return $result;
  }

  public function exclude_from_wporg($args, $url)
  {
    if (strpos($url, "api.wordpress.org/plugins/update-check") !== false) {
      $plugins = json_decode($args["body"]["plugins"], true);
      if (isset($plugins["plugins"][$this->plugin_slug])) {
        unset($plugins["plugins"][$this->plugin_slug]);
        $args["body"]["plugins"] = json_encode($plugins);
      }
    }
    return $args;
  }
}
