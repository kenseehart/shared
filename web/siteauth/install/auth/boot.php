<?php
// Starts siteauth with this site's config.php. Put here by the deploy (kenseehart/shared web/siteauth/install).
define('SITEAUTH', 1);
require_once __DIR__ . '/lib/siteauth.php';
SiteAuth::boot(require __DIR__ . '/config.php');
