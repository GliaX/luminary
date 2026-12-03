<?php
/**
 * Glia patch: mixed group membership models.
 *
 * Glia's directory has both groupOfNames (member=<DN>) and posixGroup
 * (memberUid=<uid>) groups at the same level. Upstream Luminary selects one
 * model globally, so the account manager shows no groups for users in the
 * other model.
 *
 * This patch replaces the membership functions with per-group detection:
 *   posixGroup        -> memberUid
 *   groupOfNames      -> member (resolved to the user's uid when displayed)
 *   groupOfUniqueNames-> uniqueMember (also resolved to uid)
 *
 * Applied at image build time; fails loudly if upstream functions change.
 */

$file = '/opt/luminary/includes/ldap_functions.inc.php';
$source = file_get_contents($file);
if ($source === false) {
    fwrite(STDERR, "cannot read $file\n");
    exit(1);
}

function replace_function(&$source, $name, $new, $label) {
    $needle = "function $name(";
    $start = strpos($source, $needle);
    if ($start === false) {
        fwrite(STDERR, "$label function not found; refusing to build\n");
        exit(1);
    }
    $next = strpos($source, "\nfunction ", $start + strlen($needle));
    if ($next === false) {
        fwrite(STDERR, "$label function end not found; refusing to build\n");
        exit(1);
    }
    $source = substr($source, 0, $start) . $new . substr($source, $next);
    echo "$label applied\n";
}

$helpers = <<<'PHP'

##################################

function glia_group_spec($ldap_connection, $group_name) {
    global $LDAP;

    $group_dn = "{$LDAP['group_attribute']}="
        . ldap_escape($group_name, "", LDAP_ESCAPE_FILTER)
        . ",{$LDAP['group_dn']}";
    $search = @ldap_read($ldap_connection, $group_dn, '(objectClass=*)', array('objectClass'));
    if (!$search) {
        return NULL;
    }
    $entry = ldap_get_entries($ldap_connection, $search);
    if (!$entry || $entry['count'] < 1 || !isset($entry[0]['objectclass'])) {
        return NULL;
    }

    $classes = array();
    for ($i = 0; $i < $entry[0]['objectclass']['count']; $i++) {
        $classes[] = strtolower($entry[0]['objectclass'][$i]);
    }
    if (in_array('groupofuniquenames', $classes)) {
        return array('attribute' => 'uniqueMember', 'uses_uid' => FALSE);
    }
    if (in_array('groupofnames', $classes)) {
        return array('attribute' => 'member', 'uses_uid' => FALSE);
    }
    if (in_array('posixgroup', $classes)) {
        return array('attribute' => 'memberUid', 'uses_uid' => TRUE);
    }

    return array(
        'attribute' => $LDAP['group_membership_attribute'],
        'uses_uid' => $LDAP['group_membership_uses_uid'] == TRUE,
    );
}

function glia_user_identity($ldap_connection, $username) {
    global $LDAP;

    $uid = $username;
    $dn = $username;
    $account_attribute = strtolower($LDAP['account_attribute']);

    if (strpos($username, '=') === false) {
        $query = "({$LDAP['account_attribute']}="
            . ldap_escape($username, "", LDAP_ESCAPE_FILTER) . ")";
        $search = @ldap_search($ldap_connection, $LDAP['user_dn'], $query,
            array('dn', $LDAP['account_attribute']));
        if ($search) {
            $entry = ldap_get_entries($ldap_connection, $search);
            if ($entry['count'] == 1) {
                $dn = $entry[0]['dn'];
                if (isset($entry[0][$account_attribute])) {
                    $uid = $entry[0][$account_attribute][0];
                }
            }
        }
    } else {
        $read = @ldap_read($ldap_connection, $username, '(objectClass=*)',
            array($LDAP['account_attribute']));
        if ($read) {
            $entry = ldap_get_entries($ldap_connection, $read);
            if ($entry['count'] == 1 && isset($entry[0][$account_attribute])) {
                $uid = $entry[0][$account_attribute][0];
            }
        }
    }

    return array('uid' => $uid, 'dn' => $dn);
}

function glia_account_id_from_dn($ldap_connection, $dn) {
    global $LDAP;

    $read = @ldap_read($ldap_connection, $dn, '(objectClass=*)',
        array($LDAP['account_attribute']));
    if ($read) {
        $entry = ldap_get_entries($ldap_connection, $read);
        $key = strtolower($LDAP['account_attribute']);
        if ($entry['count'] == 1 && isset($entry[0][$key])) {
            return $entry[0][$key][0];
        }
    }

    // Fallback for a DN whose entry cannot be read: use the first RDN value.
    if (preg_match('/^(?:uid|cn)=([^,]+)/i', $dn, $match)) {
        return $match[1];
    }
    return $dn;
}
PHP;
$closing = strrpos($source, '?>');
if ($closing !== false) {
    $source = substr($source, 0, $closing) . "\n\n" . $helpers . substr($source, $closing);
} else {
    $source .= "\n\n" . $helpers;
}

replace_function($source, 'ldap_user_group_membership', <<<'PHP'
function ldap_user_group_membership($ldap_connection, $username) {
    global $log_prefix, $LDAP, $LDAP_DEBUG;

    $identity = glia_user_identity($ldap_connection, $username);
    $uid = $identity['uid'];
    $dn = $identity['dn'];

    $filters = array();
    if ($uid !== '') {
        $filters[] = '(&(objectClass=posixGroup)(memberUid='
            . ldap_escape($uid, "", LDAP_ESCAPE_FILTER) . '))';
    }
    if ($dn !== '') {
        $filters[] = '(&(objectClass=groupOfNames)(member='
            . ldap_escape($dn, "", LDAP_ESCAPE_FILTER) . '))';
        $filters[] = '(&(objectClass=groupOfUniqueNames)(uniqueMember='
            . ldap_escape($dn, "", LDAP_ESCAPE_FILTER) . '))';
    }
    if (empty($filters)) {
        return array();
    }

    $query = '(|' . implode('', $filters) . ')';
    $search = @ldap_search($ldap_connection, "{$LDAP['group_dn']}", $query,
        array($LDAP['group_attribute']));
    if (!$search) {
        if ($LDAP_DEBUG == TRUE) {
            error_log("$log_prefix ldap_user_group_membership: search failed: "
                . ldap_error($ldap_connection), 0);
        }
        return array();
    }

    $result = ldap_get_entries($ldap_connection, $search);
    $groups = array();
    foreach ($result as $record) {
        if (isset($record[$LDAP['group_attribute']][0])) {
            $groups[] = $record[$LDAP['group_attribute']][0];
        }
    }
    $groups = array_values(array_unique($groups));
    sort($groups);
    return $groups;
}
PHP, 'mixed-user-group-membership');

replace_function($source, 'ldap_get_group_members', <<<'PHP'
function ldap_get_group_members($ldap_connection, $group_name, $start = 0,
    $entries = NULL, $sort = "asc") {
    global $log_prefix, $LDAP, $LDAP_DEBUG;

    $spec = glia_group_spec($ldap_connection, $group_name);
    if ($spec === NULL) {
        return array();
    }
    $attribute = $spec['attribute'];
    $lower_attribute = strtolower($attribute);
    $uses_uid = $spec['uses_uid'];

    $query = "({$LDAP['group_attribute']}="
        . ldap_escape($group_name, "", LDAP_ESCAPE_FILTER) . ")";
    $search = @ldap_search($ldap_connection, "{$LDAP['group_dn']}", $query,
        array($attribute));
    if ($search === false) {
        if ($LDAP_DEBUG == TRUE) {
            error_log("$log_prefix ldap_get_group_members: search failed for "
                . "{$group_name}: " . ldap_error($ldap_connection), 0);
        }
        return array();
    }

    $result = ldap_get_entries($ldap_connection, $search);
    if (!$result || $result['count'] < 1 || !isset($result[0][$lower_attribute])) {
        return array();
    }

    $records = array();
    foreach ($result[0][$lower_attribute] as $key => $value) {
        if ($key === 'count' || $value === '' || $value === 'cn=placeholder') {
            continue;
        }
        $records[] = $uses_uid
            ? $value
            : glia_account_id_from_dn($ldap_connection, $value);
    }

    if ($sort == "asc") {
        sort($records);
    } else {
        rsort($records);
    }
    return array_slice($records, $start, $entries);
}
PHP, 'mixed-group-members');

replace_function($source, 'ldap_is_group_member', <<<'PHP'
function ldap_is_group_member($ldap_connection, $group_name, $username) {
    global $log_prefix, $LDAP, $LDAP_DEBUG;

    $spec = glia_group_spec($ldap_connection, $group_name);
    if ($spec === NULL) {
        return FALSE;
    }
    $identity = glia_user_identity($ldap_connection, $username);
    $value = $spec['uses_uid'] ? $identity['uid'] : $identity['dn'];
    $attribute = $spec['attribute'];
    $lower_attribute = strtolower($attribute);

    $query = "({$LDAP['group_attribute']}="
        . ldap_escape($group_name, "", LDAP_ESCAPE_FILTER) . ")";
    $search = @ldap_search($ldap_connection, "{$LDAP['group_dn']}", $query,
        array($attribute));
    if (!$search) {
        return FALSE;
    }
    $entry = ldap_get_entries($ldap_connection, $search);
    if (!$entry || $entry['count'] < 1 || !isset($entry[0][$lower_attribute])) {
        return FALSE;
    }
    foreach ($entry[0][$lower_attribute] as $key => $member) {
        if ($key !== 'count' && strcasecmp($member, $value) === 0) {
            return TRUE;
        }
    }
    return FALSE;
}
PHP, 'mixed-is-group-member');

replace_function($source, 'ldap_add_member_to_group', <<<'PHP'
function ldap_add_member_to_group($ldap_connection, $group_name, $username) {
    global $log_prefix, $LDAP, $LDAP_DEBUG, $MFA_FEATURE_ENABLED;

    $account_identifier = $username;
    $spec = glia_group_spec($ldap_connection, $group_name);
    if ($spec === NULL) {
        return FALSE;
    }
    $identity = glia_user_identity($ldap_connection, $username);
    $value = $spec['uses_uid'] ? $identity['uid'] : $identity['dn'];
    $attribute = $spec['attribute'];
    $group_dn = "{$LDAP['group_attribute']}="
        . ldap_escape($group_name, "", LDAP_ESCAPE_FILTER)
        . ",{$LDAP['group_dn']}";

    if (!$spec['uses_uid'] && empty(ldap_get_group_members($ldap_connection, $group_name))) {
        @ldap_mod_del($ldap_connection, $group_dn, array($attribute => 'cn=placeholder'));
    }

    $update = @ldap_mod_add($ldap_connection, $group_dn, array($attribute => $value));
    if ($update) {
        error_log("$log_prefix Added $value to group '$group_name'", 0);
        if ($MFA_FEATURE_ENABLED == TRUE) {
            include_once "totp_functions.inc.php";
            if (totp_group_requires_mfa($ldap_connection, $group_name)) {
                totp_start_grace_period($ldap_connection, $account_identifier);
            }
        }
        return TRUE;
    }

    ldap_get_option($ldap_connection, LDAP_OPT_DIAGNOSTIC_MESSAGE, $detailed_err);
    error_log("$log_prefix Couldn't add $value to group '{$group_name}': "
        . ldap_error($ldap_connection) . " -- " . $detailed_err, 0);
    return FALSE;
}
PHP, 'mixed-add-member');

replace_function($source, 'ldap_delete_member_from_group', <<<'PHP'
function ldap_delete_member_from_group($ldap_connection, $group_name, $username) {
    global $log_prefix, $LDAP, $LDAP_DEBUG, $USER_ID;

    if ($group_name == $LDAP['admins_group'] && $username == $USER_ID) {
        error_log("$log_prefix Won't remove {$username} from {$group_name} because "
            . "you're logged in as {$username} and {$group_name} is the admin group.", 0);
        return FALSE;
    }

    $spec = glia_group_spec($ldap_connection, $group_name);
    if ($spec === NULL) {
        return FALSE;
    }
    $identity = glia_user_identity($ldap_connection, $username);
    $value = $spec['uses_uid'] ? $identity['uid'] : $identity['dn'];
    $attribute = $spec['attribute'];
    $group_dn = "{$LDAP['group_attribute']}="
        . ldap_escape($group_name, "", LDAP_ESCAPE_FILTER)
        . ",{$LDAP['group_dn']}";

    $update = @ldap_mod_del($ldap_connection, $group_dn, array($attribute => $value));
    if (!$update) {
        error_log("$log_prefix Couldn't remove '$value' from {$group_name}: "
            . ldap_error($ldap_connection), 0);
        return FALSE;
    }

    error_log("$log_prefix Removed '$value' from $group_name", 0);
    if (!$spec['uses_uid'] && empty(ldap_get_group_members($ldap_connection, $group_name))) {
        $placeholder = @ldap_mod_add($ldap_connection, $group_dn,
            array($attribute => 'cn=placeholder'));
        if (!$placeholder) {
            error_log("$log_prefix Warning: couldn't add placeholder to empty group "
                . "'$group_name': " . ldap_error($ldap_connection), 0);
        }
    }
    return TRUE;
}
PHP, 'mixed-delete-member');

if (file_put_contents($file, $source) === false) {
    fwrite(STDERR, "cannot write $file\n");
    exit(1);
}
echo "mixed-group-membership patch applied\n";
