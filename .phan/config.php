<?php

$cfg = require __DIR__ . '/../vendor/mediawiki/mediawiki-phan-config/src/config.php';

// ChatbotRagContent is an optional dependency: the question handler and the
// listChangedRagPages script call it only when it is loaded. Give phan its
// source so those calls are checked against the real signature instead of
// being reported as an undeclared class. Kol-Zchut keeps it under
// extensions/WikiRights/; the standard location is tried too. $IP is core
// (MW_INSTALL_PATH), as resolved by the base config above. Only src/ is read:
// the extension's own vendor/ would redeclare core's libraries.
$ragContentDirs = filterDirs( [
	$IP . '/extensions/ChatbotRagContent/src',
	$IP . '/extensions/WikiRights/ChatbotRagContent/src',
] );
$cfg['directory_list'] = array_merge( $cfg['directory_list'], $ragContentDirs );
$cfg['exclude_analysis_directory_list'] = array_merge(
	$cfg['exclude_analysis_directory_list'],
	$ragContentDirs
);

return $cfg;
