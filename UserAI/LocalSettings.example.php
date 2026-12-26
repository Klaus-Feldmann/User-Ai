<?php
// Add after loading SemanticWikiSchema and WikiBaseBridge, if used.
wfLoadExtension( 'UserAI' );
$wgUserAIEnabled = true;
// Replace these example numeric MediaWiki user IDs with the actual IDs.
$wgUserAIAssistants = [ 100 => 101 ];
// Optional wiki-specific guidance for the assistant.
$wgUserAISourcePolicy = null;
// Public external research through the AI client is allowed by default.
// This is an assistant policy, not a network or client-tool permission.
// $wgUserAIAllowExternalResearch = false;
// Optional lifetime of a newly activated connection in whole hours. Default: 2.
// $wgUserAIConnectionLifetimeHours = 2;

// Assign authorized human and assistant accounts to uai-editor using Special:UserRights.
// Keep any deliberate native MediaWiki rights/rate limit settings under the new group name.
