# Glia Luminary — user.glia.org

[Luminary](https://github.com/wheelybird/luminary) (LDAP account manager) at
**https://user.glia.org**, replacing LAM and FusionDirectory.

- Directory: cluster OpenLDAP at `ldaps://auth.glia.org:636`
- Namespace `luminary`, image `ghcr.io/gliax/luminary:2.3.0-glia2`
  (upstream `wheelybird/luminary` 2.3.0 + the Glia patches below)
- TLS terminates at ingress (cert-manager, DNS-01); Luminary itself runs HTTP
  (`NO_HTTPS=TRUE`) behind it.
- **Public**: no IP allowlist on the droplet vhost or the ingress. Access is
  gated by Luminary/LDAP authentication; the login rate limiter is active.

## Request path

```
client -> DNS *.glia.org -> droplet nginx (certbot TLS)
       -> ingress-nginx LB 159.203.50.191
       -> luminary Service -> pod (Apache/Luminary, HTTP :80)
```

The droplet front is there because `user.glia.org` resolves through the
`*.glia.org` wildcard, which points at the droplet; the vhost proxies to the
cluster. The vhost source is `deploy/nginx-user.glia.org.conf` (install as
`/etc/nginx/sites-available/user.glia.org`, symlink into `sites-enabled`,
`nginx -t && nginx -s reload`).

Both nginx layers set `client_max_body_size 10m` so profile edits reach
Luminary. The app keeps its own **500 KB** JPEG profile-photo limit; the proxy
limit only prevents an opaque 413 and lets Luminary show its useful limit
message.

## Why a patched image

This directory stores people as `cn=<Full Name>,...` with `uid` as an
attribute. Luminary 2.3.0 derives the logged-in account id from the DN with a
`uid=.../cn=...` regex, which finds nothing on cn-style DNs and refuses the
login. `image/patch-glia.php` replaces that with the account attribute from the
LDAP result (falling back to the submitted username).

The same patch adds a configurable user search base. People exist both directly
under `ou=users` and under org-nested OUs (`ou=users,o=Glia,...`); upstream
hardcodes `ou=<LDAP_USER_OU>,<base>`, so the nested majority was invisible.
`LDAP_USER_SEARCH_BASE=dc=emlondon,dc=ca` makes listings/login search the whole
tree, while `LDAP_USER_CREATION_BASE=ou=users,dc=emlondon,dc=ca` keeps new
accounts flat. The build fails if either upstream block is not found.

Two more directory-shape adjustments are done via supported env vars:

- `FORCE_RFC2307BIS=TRUE` + `LDAP_GROUP_MEMBERSHIP_ATTRIBUTE=member` and
  `LDAP_GROUP_MEMBERSHIP_USES_UID=FALSE` — the tree uses `groupOfNames`/`member`
  (`root_admin` is the admin group), not `uniqueMember`.
- `LDAP_USER_OU=users`, `LDAP_GROUP_OU=groups`, `LDAP_ADMINS_GROUP=root_admin`.

## Secrets (not in this repo)

```bash
kubectl -n luminary create secret generic luminary-ldap \
  --from-literal=password='<ldap cn=admin password>'
kubectl -n luminary create secret generic ghcr-pull \
  --from-file=.dockerconfigjson="$HOME/.docker/config.json" \
  --type=kubernetes.io/dockerconfigjson
```

## Build / deploy

```bash
make build      # builds ghcr.io/gliax/luminary:2.3.0-glia2
make push
make deploy     # kubectl apply -f deploy/luminary.yaml
```

## LDAP app-data entries

Luminary expects its own storage entries; these were created once via its
setup flow:

- `cn=lastUID,dc=emlondon,dc=ca` (device, serialnumber)
- `cn=lastGID,dc=emlondon,dc=ca` (device, serialnumber)
- `ou=applications,dc=emlondon,dc=ca`
- `cn=luminary,ou=applications,dc=emlondon,dc=ca` (device, extensibleObject)

## Known limitations / quirks

- User searches span the whole tree (patched), so top-level and org-nested
  people both appear. New accounts still land flat under `ou=users`, and the
  group listing remains `ou=groups` only (org-nested groups are not listed).
- Group membership supports both directory models in the same tree:
  `groupOfNames`/`member` and `posixGroup`/`memberUid` (also
  `groupOfUniqueNames`/`uniqueMember`). The account manager resolves each
  group independently; it does not force one global membership attribute.
- The setup page still reports the OUs and `root_admin` as "missing" — false
  negatives from its flat-directory checks. Don't run those "fix" items.
- Mail: only the standard `mail` attribute is editable. `gosaMailAccount`
  aliases (`gosaMailAlternateAddress`) and gosa-style groups are not managed
  by Luminary; that needs a custom module or scripts.
- Group creation should be tested before relying on it: with RFC2307bis forced,
  Luminary may add `groupOfUniqueNames`/`uniqueMember` to new groups. Set
  `LDAP_GROUP_ADDITIONAL_OBJECTCLASSES` only after deciding the group model.
- `root_admin` membership is the admin gate; non-members can log in but only
  see their own home/profile pages (no account manager).
- Profile editing deliberately excludes `sshPublicKey`: the Glia LDAP schema
  does not define it, and rendering an empty `sshpublickey[]` field made every
  profile update fail with `Undefined attribute type`. Editable fields are
  `telephonenumber`, `mobile`, `displayname`, `description`, `title` and
  `jpegphoto` (500 KB limit).
