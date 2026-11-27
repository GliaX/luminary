<?php
/**
 * Glia patch for Luminary 2.3.0.
 *
 * Luminary derives the logged-in account id from the DN using
 *   preg_match("/(uid|cn)=...,/")
 * but this directory uses cn=<Full Name> RDN with uid as an attribute, so the
 * regex returns nothing and login fails. Use the account attribute from the
 * LDAP result instead, falling back to the submitted username.
 *
 * Applied at image build time; fails loudly if upstream markup changes.
 */

$file = '/opt/luminary/includes/ldap_functions.inc.php';
$source = file_get_contents($file);
if ($source === false) {
    fwrite(STDERR, "cannot read $file\n");
    exit(1);
}

$old = <<<'EOT'
   preg_match("/{$LDAP['account_attribute']}=(.*?),/",$result[0]['dn'],$dn_match);
   $account_id=$dn_match[1];
EOT;

$new = <<<'EOT'
   // Glia: DNs use cn=<Full Name>; the account id is the uid attribute.
   $account_id = $username;
   $account_attr = strtolower($LDAP['account_attribute']);
   if (isset($result[0][$account_attr]) && is_array($result[0][$account_attr])) {
     $account_id = $result[0][$account_attr][0];
   }
EOT;

if (strpos($source, $old) === false) {
    fwrite(STDERR, "account-id block not found; refusing to build\n");
    exit(1);
}

file_put_contents($file, str_replace($old, $new, $source));
echo "account-id patch applied\n";
