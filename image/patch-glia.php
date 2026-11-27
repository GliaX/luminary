<?php
/**
 * Glia patches for Luminary 2.3.0.
 *
 * 1. Account id: Luminary parses it out of the DN (uid=.../cn=...), but this
 *    directory uses cn=<Full Name> RDN with uid as an attribute. Use the
 *    account attribute from the LDAP result, falling back to the username.
 *
 * 2. User search base: users live both directly under ou=users and under
 *    org-nested OUs (ou=users,o=Glia,...). Luminary hardcodes
 *    ou=<LDAP_USER_OU>,<base>; allow a wider search base via
 *    LDAP_USER_SEARCH_BASE while keeping new accounts in
 *    LDAP_USER_CREATION_BASE (default: the old user DN).
 *
 * Applied at image build time; fails loudly if upstream markup changes.
 */

function replace_once($file, $old, $new, $label) {
    $source = file_get_contents($file);
    if ($source === false) {
        fwrite(STDERR, "cannot read $file\n");
        exit(1);
    }
    if (strpos($source, $old) === false) {
        fwrite(STDERR, "$label block not found; refusing to build\n");
        exit(1);
    }
    file_put_contents($file, str_replace($old, $new, $source));
    echo "$label applied\n";
}

$ldap = '/opt/luminary/includes/ldap_functions.inc.php';
$config = '/opt/luminary/includes/config_registry.inc.php';

replace_once(
    $ldap,
    <<<'EOT'
   preg_match("/{$LDAP['account_attribute']}=(.*?),/",$result[0]['dn'],$dn_match);
   $account_id=$dn_match[1];
EOT,
    <<<'EOT'
   // Glia: DNs use cn=<Full Name>; the account id is the uid attribute.
   $account_id = $username;
   $account_attr = strtolower($LDAP['account_attribute']);
   if (isset($result[0][$account_attr]) && is_array($result[0][$account_attr])) {
     $account_id = $result[0][$account_attr][0];
   }
EOT,
    'account-id'
);

replace_once(
    $config,
    '$LDAP[\'user_dn\'] = "ou={$LDAP[\'user_ou\']},{$LDAP[\'base_dn\']}";',
    <<<'EOT'
$LDAP['user_dn'] = getenv('LDAP_USER_SEARCH_BASE') ?: "ou={$LDAP['user_ou']},{$LDAP['base_dn']}";
$LDAP['user_creation_dn'] = getenv('LDAP_USER_CREATION_BASE') ?: "ou={$LDAP['user_ou']},{$LDAP['base_dn']}";
EOT,
    'user-search-base'
);

replace_once(
    $ldap,
    '"' . '{$LDAP[\'account_attribute\']}=$account_identifier,{$LDAP[\'user_dn\']}"',
    '"' . '{$LDAP[\'account_attribute\']}=$account_identifier,{$LDAP[\'user_creation_dn\']}"',
    'user-creation-dn'
);
