#!/bin/bash
# Mise en ligne de dotCRM en FTPS (FTP chiffré) avec curl, déjà présent sur macOS : rien à installer.
#
#   tools/deploy.sh            envoie les fichiers nouveaux ou modifiés depuis le dernier envoi
#   tools/deploy.sh --dry-run  liste ce qui serait envoyé, sans se connecter
#   tools/deploy.sh --all      renvoie tous les fichiers (ex. après un changement de serveur)
#
# Réglages : .deploy.env à la racine (copie de tools/deploy.env.example ; ignoré par Git, jamais envoyé).
# Mot de passe : FTPS_PASSWORD dans .deploy.env, sinon le trousseau macOS (mot de passe Internet hôte + identifiant).
# Suivi : .deploy-state garde l'empreinte de chaque fichier envoyé, pour n'envoyer ensuite que ce qui a changé.
#
# Jamais envoyés : config.php et data/ (propres au serveur, créés par setup.php ; seul data/.htaccess part),
# .git, tools/, les fichiers .md, les réglages locaux. Rien n'est supprimé sur le serveur.

set -euo pipefail
cd "$(dirname "$0")/.."

MODE="upload"
case "${1:-}" in
    --dry-run) MODE="dry-run" ;;
    --all) MODE="all" ;;
    "") ;;
    *) echo "Option inconnue : $1 (--dry-run ou --all)" >&2; exit 1 ;;
esac

if [[ ! -f .deploy.env ]]; then
    echo "Fichier .deploy.env absent : copiez tools/deploy.env.example vers .deploy.env et renseignez-le." >&2
    exit 1
fi
chmod 600 .deploy.env
# shellcheck source=/dev/null
source .deploy.env
: "${FTPS_HOST:?FTPS_HOST manquant dans .deploy.env}"
: "${FTPS_USER:?FTPS_USER manquant dans .deploy.env}"
FTPS_REMOTE_DIR="${FTPS_REMOTE_DIR:-/}"
FTPS_MODE="${FTPS_MODE:-explicit}"   # explicit (port 21) ou implicit (port 990)

# ---------- Fichiers à publier ----------
EXCLUDE='^\.git/|^\.gitignore$|^\.claude/|^\.vscode/|^\.deploy|(^|/)\.DS_Store$|^config\.php$|^data/|^tools/|\.md$'
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

{
    find . -type f | sed 's|^\./||' | grep -Ev "$EXCLUDE" || true
    [[ -f data/.htaccess ]] && echo "data/.htaccess"
} | LC_ALL=C sort > "$WORK/files"

# Empreinte de chaque fichier : "empreinte  chemin"
tr '\n' '\0' < "$WORK/files" | xargs -0 shasum -a 256 | LC_ALL=C sort -k2 > "$WORK/current"
touch .deploy-state
if [[ "$MODE" == "all" ]]; then
    cp "$WORK/current" "$WORK/todo"
else
    LC_ALL=C sort .deploy-state > "$WORK/state"
    LC_ALL=C sort "$WORK/current" | LC_ALL=C comm -23 - "$WORK/state" > "$WORK/todo"
fi
COUNT=$(wc -l < "$WORK/todo" | tr -d ' ')

if [[ "$COUNT" -eq 0 ]]; then
    echo "Rien à envoyer : le serveur est à jour (d'après .deploy-state)."
    exit 0
fi

if [[ "$MODE" == "dry-run" ]]; then
    echo "$COUNT fichier(s) seraient envoyés vers $FTPS_HOST${FTPS_REMOTE_DIR} :"
    cut -c67- "$WORK/todo" | sed 's/^/  /'
    exit 0
fi

# ---------- Mot de passe ----------
if [[ -z "${FTPS_PASSWORD:-}" ]] && ! FTPS_PASSWORD="$(security find-internet-password -s "$FTPS_HOST" -a "$FTPS_USER" -w 2>/dev/null)"; then
    echo "Mot de passe introuvable : ajoutez FTPS_PASSWORD=\"…\" dans .deploy.env (ou une entrée dans le trousseau)." >&2
    exit 1
fi

# ---------- Envoi : une seule connexion curl pour tous les fichiers ----------
# La configuration (identifiants compris) passe par l'entrée standard : rien dans la ligne de commande.
escape() { local s="${1//\\/\\\\}"; printf '%s' "${s//\"/\\\"}"; }
urlpath() { local s="${1//%/%25}"; s="${s// /%20}"; s="${s//#/%23}"; printf '%s' "$s"; }
SCHEME="ftp"
[[ "$FTPS_MODE" == "implicit" ]] && SCHEME="ftps"
BASE="$SCHEME://$FTPS_HOST$(urlpath "${FTPS_REMOTE_DIR%/}")"

{
    printf 'user = "%s:%s"\n' "$(escape "$FTPS_USER")" "$(escape "$FTPS_PASSWORD")"
    while IFS= read -r line; do
        path="${line:66}"
        printf 'upload-file = "%s"\nurl = "%s/%s"\n' "$(escape "$path")" "$BASE" "$(escape "$(urlpath "$path")")"
    done < "$WORK/todo"
} > "$WORK/curl.conf"
chmod 600 "$WORK/curl.conf"
unset FTPS_PASSWORD

echo "Envoi de $COUNT fichier(s) vers $FTPS_USER@$FTPS_HOST${FTPS_REMOTE_DIR} (FTPS $FTPS_MODE)…"
if curl --silent --show-error --ssl-reqd --ftp-create-dirs --connect-timeout 20 --retry 2 \
        --write-out '  %{url_effective} : %{response_code}\n' -K - < "$WORK/curl.conf" \
        | sed -E 's#^  [a-z]+://[^/]+#  #'; then
    # Mémorise ce qui est en ligne : ancien état mis à jour avec les fichiers envoyés
    { awk 'NR==FNR { sent[substr($0, 67)] = 1; next } !(substr($0, 67) in sent)' "$WORK/todo" .deploy-state; cat "$WORK/todo"; } \
        | LC_ALL=C sort -k2 > "$WORK/newstate"
    mv "$WORK/newstate" .deploy-state
    echo "Terminé : $COUNT fichier(s) envoyé(s)."
else
    echo "Échec de l'envoi (voir le message ci-dessus) : rien n'est marqué comme envoyé, relancez le script." >&2
    exit 1
fi
