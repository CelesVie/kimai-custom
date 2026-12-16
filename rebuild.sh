#!/usr/bin/env bash
#
# rebuild.sh — bangun ulang image Kimai custom (HH:MM:SS) untuk versi Kimai baru,
# lalu kirim ke VM kantor dan (opsional) deploy.
#
# Pakai:
#   ./rebuild.sh 2.75.0                 # build + transfer + deploy
#   ./rebuild.sh 2.75.0 --build-only    # sampai image lokal saja, tanpa VM
#   ./rebuild.sh 2.75.0 --no-deploy     # build + transfer, compose tidak disentuh
#   ./rebuild.sh                        # pakai tag Kimai terbaru
#
# Env override:
#   VM_HOST=<host_ssh_vm>  REMOTE_DIR=/opt/kimai  CONTAINER=kimai-app
#   BACKUP_DIR=$HOME  NO_ROLLBACK_BACKUP=1
#
# Target VM default dibaca dari .deploy.env (file lokal, di-ignore Git). Lihat komentar
# di bagian "Target deploy" di bawah.
#
set -euo pipefail

REPO_DIR="${KIMAI_REBUILD_REPO:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)}"
SELF_PATH="$(readlink -f "${BASH_SOURCE[0]}" 2>/dev/null || echo "${BASH_SOURCE[0]}")"
cd "$REPO_DIR"

# Skrip ini hidup di dalam repo yang branch-nya dia ganti sendiri. Kalau di-track
# dan `git switch` ke tag (yang belum punya file ini), bash kehilangan sumber
# skripnya di tengah jalan. Jadi jalankan dari salinan sementara.
if [ "${KIMAI_REBUILD_REEXEC:-0}" != "1" ] && [ -f "$SELF_PATH" ]; then
    TMP_SELF="$(mktemp /tmp/kimai-rebuild-XXXXXX.sh)"
    cp "$SELF_PATH" "$TMP_SELF" && chmod +x "$TMP_SELF"
    export KIMAI_REBUILD_REEXEC=1 KIMAI_REBUILD_REPO="$REPO_DIR"
    exec "$TMP_SELF" "$@"
fi
# Setelah re-exec, BASH_SOURCE[0] adalah salinan di /tmp. Itu sumber pemulihan
# yang tahan `git switch`: file di repo bisa sudah dihapus saat dibutuhkan.
REPO_SCRIPT="$REPO_DIR/rebuild.sh"
SELF_PATH="${BASH_SOURCE[0]}"
trap 'rm -f "${BASH_SOURCE[0]}"' EXIT

VM_HOST="${VM_HOST:-}"
REMOTE_DIR="${REMOTE_DIR:-/opt/kimai}"
CONTAINER="${CONTAINER:-kimai-app}"
BACKUP_DIR="${BACKUP_DIR:-$HOME}"
BUILD_BASE="apache"                    # cocok dengan kimai/kimai2:apache
TZ_BUILD="Asia/Jakarta"
PATCH_SUBJECT='^custom: render durations'

# Target deploy (host SSH VM kantor) sengaja TIDAK ditulis di repo. Isinya ada di
# .deploy.env (di-ignore Git, dibuat manual di mesin yang punya akses VM):
#   VM_HOST=host-ssh-atau-ip
#   REMOTE_DIR=/opt/kimai     # opsional
# Nilai dari environment (VM_HOST=... ./rebuild.sh) menang atas file.
_ENV_VM_HOST="${VM_HOST:-}"
_ENV_REMOTE_DIR="${REMOTE_DIR:-}"
DEPLOY_ENV="$REPO_DIR/.deploy.env"
if [ -f "$DEPLOY_ENV" ]; then
    set -a
    # shellcheck disable=SC1090
    . "$DEPLOY_ENV"
    set +a
fi
VM_HOST="${_ENV_VM_HOST:-${VM_HOST:-}}"
REMOTE_DIR="${_ENV_REMOTE_DIR:-${REMOTE_DIR:-/opt/kimai}}"

# ---------------------------------------------------------------- output ---
if [ -t 1 ]; then
    C_OK=$'\033[32m'; C_WARN=$'\033[33m'; C_ERR=$'\033[31m'; C_HDR=$'\033[1;36m'; C_OFF=$'\033[0m'
else
    C_OK=; C_WARN=; C_ERR=; C_HDR=; C_OFF=
fi
step() { printf '\n%s==> %s%s\n' "$C_HDR" "$*" "$C_OFF"; }
ok()   { printf '    %sok%s   %s\n' "$C_OK" "$C_OFF" "$*"; }
info() { printf '         %s\n' "$*"; }
warn() { printf '    %swarn%s %s\n' "$C_WARN" "$C_OFF" "$*" >&2; }
die()  { printf '\n%serror%s %s\n' "$C_ERR" "$C_OFF" "$*" >&2; exit 1; }

# ------------------------------------------------------------- arguments ---
BUILD_ONLY=0
NO_DEPLOY=0
VERSION=""
for arg in "$@"; do
    case "$arg" in
        --build-only) BUILD_ONLY=1 ;;
        --no-deploy)  NO_DEPLOY=1 ;;
        -h|--help)    sed -n '2,18p' "${BASH_SOURCE[0]}" | sed -n '/^#/s/^# \{0,1\}//p'; exit 0 ;;
        -*)           die "argumen tidak dikenal: $arg" ;;
        *)            VERSION="$arg" ;;
    esac
done

# --------------------------------------------------------------- rollback ---
ROLLBACK_COMPOSE=""
ROLLBACK_IMAGE_TAR=""
DEPLOY_STARTED=0

on_error() {
    local rc=$?
    printf '\n%serror%s gagal di baris %s (exit %s)\n' "$C_ERR" "$C_OFF" "${BASH_LINENO[0]}" "$rc" >&2
    if [ "$DEPLOY_STARTED" = "1" ]; then
        printf '%sROLLBACK dimulai%s\n' "$C_WARN" "$C_OFF" >&2
        if [ -n "$ROLLBACK_COMPOSE" ] && ssh -o BatchMode=yes "$VM_HOST" "test -f '$ROLLBACK_COMPOSE'" 2>/dev/null; then
            ssh -o BatchMode=yes "$VM_HOST" "cd '$REMOTE_DIR' && cp '$ROLLBACK_COMPOSE' docker-compose.yml" \
                && printf '    compose dikembalikan dari %s\n' "$ROLLBACK_COMPOSE" >&2
        fi
        if [ -n "$ROLLBACK_IMAGE_TAR" ] && ssh -o BatchMode=yes "$VM_HOST" "test -f '$ROLLBACK_IMAGE_TAR'" 2>/dev/null; then
            ssh -o BatchMode=yes "$VM_HOST" "gunzip -c '$ROLLBACK_IMAGE_TAR' | docker load" >/dev/null 2>&1 \
                && printf '    image lama dimuat ulang dari %s\n' "$ROLLBACK_IMAGE_TAR" >&2
        fi
        ssh -o BatchMode=yes "$VM_HOST" "cd '$REMOTE_DIR' && docker compose up -d" >/dev/null 2>&1 \
            && printf '    compose up -d dijalankan ulang; cek: ssh %s docker ps\n' "$VM_HOST" >&2
    fi
    exit "$rc"
}
trap on_error ERR

# -------------------------------------------------------------- preflight ---
step "Preflight"
for bin in git pnpm node docker gzip base64 openssl; do
    command -v "$bin" >/dev/null 2>&1 || die "$bin tidak ada di PATH"
done
docker info >/dev/null 2>&1 || die "docker daemon tidak jalan (start Docker Desktop / service)"
ok "git $(git --version | awk '{print $3}'), pnpm $(pnpm --version), node $(node -v), docker $(docker version --format '{{.Server.Version}}')"
if [ "$BUILD_ONLY" != "1" ] && [ -z "$VM_HOST" ]; then
    die "VM_HOST belum diset. Buat .deploy.env di samping skrip ini (di-ignore Git):
      VM_HOST=<host_ssh_vm>
    atau jalankan: VM_HOST=<host> ./rebuild.sh <versi>"
fi
[ "$BUILD_ONLY" = "1" ] || { ssh -o BatchMode=yes -o ConnectTimeout=10 "$VM_HOST" true 2>/dev/null || die "SSH ke $VM_HOST gagal"; ok "ssh $VM_HOST"; }
if [ "$BUILD_ONLY" != "1" ]; then
    # Direktori compose di VM sudah pindah dari ~/kimai ke /opt/kimai.
    # Cek di awal supaya tidak gagal setelah build 2 menit.
    ssh -o BatchMode=yes "$VM_HOST" "test -f '$REMOTE_DIR/docker-compose.yml'" 2>/dev/null \
        || die "REMOTE_DIR salah atau tidak ada: $REMOTE_DIR/docker-compose.yml tidak ditemukan di $VM_HOST
    Direktori produksi sekarang /opt/kimai. Override kalau memang beda:
      REMOTE_DIR=/path/lain ./rebuild.sh <versi>"
    ACTUAL_DIR="$(ssh -o BatchMode=yes "$VM_HOST" "docker inspect $CONTAINER --format '{{index .Config.Labels \"com.docker.compose.project.working_dir\"}}' 2>/dev/null" || true)"
    if [ -n "$ACTUAL_DIR" ] && [ "$ACTUAL_DIR" != "$REMOTE_DIR" ]; then
        die "REMOTE_DIR ($REMOTE_DIR) tidak sama dengan direktori compose container berjalan ($ACTUAL_DIR)"
    fi
    ok "REMOTE_DIR=$REMOTE_DIR (compose ditemukan, cocok dengan container berjalan)"
fi
git config user.email >/dev/null 2>&1 || die "git user.email belum diset (git config user.email ...)"
git config user.name  >/dev/null 2>&1 || die "git user.name belum diset"

# ------------------------------------------------------------------ fetch ---
step "Fetch tag upstream"
UPSTREAM_REMOTE="${UPSTREAM_REMOTE:-upstream}"
UPSTREAM_URL="${UPSTREAM_URL:-https://github.com/kimai/kimai.git}"

# Klon baru dari fork ini hanya punya 'origin' (fork sendiri), yang tidak pernah
# memuat tag rilis baru. Tambahkan upstream otomatis supaya skrip tetap benar
# di mesin mana pun, bukan hanya di mesin yang sudah disiapkan manual.
if ! git remote get-url "$UPSTREAM_REMOTE" >/dev/null 2>&1; then
    if git remote get-url origin >/dev/null 2>&1 && \
       [ "$(git remote get-url origin)" != "$UPSTREAM_URL" ]; then
        git remote add "$UPSTREAM_REMOTE" "$UPSTREAM_URL"
        info "remote '$UPSTREAM_REMOTE' ditambahkan -> $UPSTREAM_URL"
    else
        UPSTREAM_REMOTE="origin"
    fi
fi
git remote get-url "$UPSTREAM_REMOTE" >/dev/null 2>&1 || die "remote upstream/origin tidak ada"
info "mengambil tag dari remote: $UPSTREAM_REMOTE ($(git remote get-url "$UPSTREAM_REMOTE"))"
git fetch --tags --quiet "$UPSTREAM_REMOTE"
ok "$(git tag --sort=-v:refname | head -1) adalah tag terbaru"

if [ -z "$VERSION" ]; then
    VERSION="$(git tag --sort=-v:refname | head -1)"
    info "versi tidak disebut, pakai terbaru: $VERSION"
fi
git rev-parse -q --verify "refs/tags/$VERSION" >/dev/null || die "tag $VERSION tidak ada"
info "target: $VERSION"

# ------------------------------------------------- commit patch yang mana? ---
step "Cari commit patch custom di branch lama"
PATCH_COMMIT="$(git log --all --format='%H %s' --grep="$PATCH_SUBJECT" | sort -r | head -1 | cut -d' ' -f1)"
[ -n "$PATCH_COMMIT" ] || die "tidak menemukan commit '$PATCH_SUBJECT' di repo ini"
ok "$(git log -1 --format='%h %s' "$PATCH_COMMIT")"
info "catatan: commit build artifact sengaja TIDAK di-cherry-pick — asset dibangun ulang"

# --------------------------------------------------------------- branch ---
BRANCH="custom-hhmmss-$VERSION"
step "Siapkan branch $BRANCH dari tag $VERSION"
git show-ref --verify --quiet "refs/heads/$BRANCH" && die "branch $BRANCH sudah ada — hapus manual dulu: git branch -D $BRANCH"
git switch --quiet --detach "$VERSION"
git switch --quiet -c "$BRANCH"
ok "di branch $BRANCH ($(git rev-parse --short HEAD))"

# PENTING: tag upstream tidak memuat rebuild.sh, jadi `git switch` barusan
# menghapusnya dari working tree. Pulihkan SEKARANG (bukan nanti setelah
# cherry-pick) supaya kegagalan di langkah mana pun tidak menghilangkan skrip.
if [ ! -f "$REPO_SCRIPT" ]; then
    if [ -f "$SELF_PATH" ]; then
        cp "$SELF_PATH" "$REPO_SCRIPT"
        chmod +x "$REPO_SCRIPT"
        info "rebuild.sh dipulihkan dari salinan sementara"
    else
        die "rebuild.sh hilang dan salinan sementara tidak ada — pulihkan dengan:
    git checkout custom-hhmmss -- rebuild.sh"
    fi
fi
# keluar dari .git/info/exclude kalau masih tercatat di sana
if grep -qxF 'rebuild.sh' .git/info/exclude 2>/dev/null; then
    sed -i '\|^rebuild\.sh$|d' .git/info/exclude
    info "rebuild.sh dikeluarkan dari .git/info/exclude"
fi

step "Cherry-pick patch HH:MM:SS"
if ! git cherry-pick --no-commit "$PATCH_COMMIT" 2>/dev/null; then
    git cherry-pick --abort 2>/dev/null || true
    git reset --hard --quiet HEAD
    git switch --quiet --detach "$VERSION"
    git branch -D "$BRANCH" --quiet 2>/dev/null || true
    printf '\n' >&2
    die "cherry-pick KONFLIK. Source upstream berubah di file yang dipatch.
    Cek manual:
      git switch -c $BRANCH $VERSION
      git cherry-pick -n $PATCH_COMMIT     # lihat konflik
      # selesaikan, lalu: git commit
    Setelah itu jalankan ulang: ./rebuild.sh $VERSION"
fi
# rebuild.sh ikut masuk commit patch supaya ada di setiap branch versi
[ -f "$REPO_SCRIPT" ] && git add -- rebuild.sh
git commit --quiet -m "custom: render durations as HH:MM:SS (rebased onto $VERSION)"
ok "patch diterapkan: $(git diff --stat HEAD~1 HEAD | tail -1 | tr -s ' ')"

# ----------------------------------------------------------------- build ---
# rebuild.sh sudah di-commit bersama patch di atas; pastikan masih ada
if [ ! -f "$REPO_SCRIPT" ] && [ -f "$SELF_PATH" ]; then
    cp "$SELF_PATH" "$REPO_SCRIPT"
    chmod +x "$REPO_SCRIPT"
    info "rebuild.sh dipulihkan dari salinan sementara"
fi

step "Build frontend (encore production)"
pnpm install --frozen-lockfile >/dev/null 2>&1 || pnpm install
pnpm run build >/tmp/kimai-rebuild-encore.log 2>&1 || {
    tail -30 /tmp/kimai-rebuild-encore.log >&2
    die "encore gagal, log: /tmp/kimai-rebuild-encore.log"
}
NEW_BUNDLE="$(grep -oE 'app\.[a-f0-9]+\.js' public/build/entrypoints.json | sort -u | head -1)"
[ -n "$NEW_BUNDLE" ] || die "entrypoints.json tidak memuat bundle app.*.js"
ok "bundle baru: $NEW_BUNDLE"

git add -A -- public/build
# skrip otomasi ikut disimpan di repo
[ -f "$REPO_SCRIPT" ] && git add -- rebuild.sh
if ! git diff --cached --quiet; then
    git commit --quiet -m "custom: rebuild frontend assets for $VERSION"
    ok "asset di-commit ke $BRANCH"
else
    info "asset tidak berubah"
fi

IMAGE="kimai-custom:$VERSION-hhmmss"
step "docker build $IMAGE"
docker build --build-arg BASE="$BUILD_BASE" --build-arg KIMAI="$VERSION" --build-arg TIMEZONE="$TZ_BUILD" \
    -t "$IMAGE" . >/tmp/kimai-rebuild-build.log 2>&1 || {
    tail -30 /tmp/kimai-rebuild-build.log >&2
    die "docker build gagal, log: /tmp/kimai-rebuild-build.log"
}
IMAGE_ID="$(docker image inspect "$IMAGE" --format '{{.Id}}' | cut -d: -f2)"
info "build ID run ini: ${IMAGE_ID:0:12} — build ulang akan beda ID walau source sama"
ok "$IMAGE ($(docker image inspect "$IMAGE" --format '{{.Size}}' | numfmt --to=iec)) id=${IMAGE_ID:0:12}"

# ---------------------------------------------- verifikasi di dalam image ---
step "Verifikasi isi image"
docker run --rm --entrypoint sh "$IMAGE" -c '
set -e
printf "    php const:   "; grep -o "FORMAT_DEFAULT = .[^;]*" /opt/kimai/src/Utils/Duration.php
printf "    floor fix:   "; grep -c "Math.floor(Math.abs" /opt/kimai/public/build/app.*.js
printf "    tick 1s:     "; grep -c ",1e3)" /opt/kimai/public/build/app.*.js
php -r "require \"/opt/kimai/vendor/autoload.php\"; \$d=new App\Utils\Duration();
echo \"    format:      \", \$d->format(45296), \" / \", \$d->format(61), PHP_EOL;"
SRI=$(grep -o "sha384-[A-Za-z0-9+/=]*" /opt/kimai/public/build/entrypoints.json | sed -n 2p)
CALC="sha384-$(openssl dgst -sha384 -binary /opt/kimai/public/build/app.*.js | base64)"
[ "$SRI" = "$CALC" ] && echo "    sri:         cocok" || { echo "    sri:         MISMATCH"; exit 1; }
' || die "verifikasi image gagal"
ok "image lolos verifikasi"

if [ "$BUILD_ONLY" = "1" ]; then
    step "Selesai (--build-only)"
    info "image lokal: $IMAGE"
    info "branch:     $BRANCH"
    exit 0
fi

# -------------------------------------------------------------- transfer ---
step "Cek ruang disk VM"
VM_AVAIL_KB="$(ssh -o BatchMode=yes "$VM_HOST" "df -Pk / | awk 'NR==2{print \$4}'")"
VM_AVAIL_MB=$((VM_AVAIL_KB / 1024))
NEED_MB=$(( $(docker image inspect "$IMAGE" --format '{{.Size}}') / 1048576 + 200 ))
info "sisa ${VM_AVAIL_MB} MB, perkiraan kebutuhan ${NEED_MB} MB"

RUNNING_IMAGE="$(ssh -o BatchMode=yes "$VM_HOST" "docker inspect $CONTAINER --format '{{.Config.Image}}' 2>/dev/null" || true)"
info "image di VM sekarang: ${RUNNING_IMAGE:-<tidak ada container>}"

if [ "${RUNNING_IMAGE}" = "$IMAGE" ]; then
    ok "image $IMAGE sudah ada di VM"
    ALREADY_LOADED=1
else
    ALREADY_LOADED=0
fi

if [ "$ALREADY_LOADED" = "0" ] && [ "$VM_AVAIL_MB" -lt "$NEED_MB" ] && [ "$NO_DEPLOY" = "1" ]; then
    die "ruang VM tidak cukup (${VM_AVAIL_MB} MB < ${NEED_MB} MB) dan --no-deploy tidak boleh
    melepas image lama. Jalankan tanpa --no-deploy, atau kosongkan ruang dulu."
fi

if [ "$ALREADY_LOADED" = "0" ] && [ "$VM_AVAIL_MB" -lt "$NEED_MB" ]; then
    warn "ruang tidak cukup untuk menampung dua image sekaligus"
    if [ "${NO_ROLLBACK_BACKUP:-0}" != "1" ] && [ -n "${RUNNING_IMAGE}" ]; then
        ROLLBACK_LOCAL="$BACKUP_DIR/$(echo "$RUNNING_IMAGE" | tr '/:' '__')-backup.tar.gz"
        step "Simpan image lama ke WSL sebagai rollback: $ROLLBACK_LOCAL"
        if [ -f "$ROLLBACK_LOCAL" ]; then
            ok "sudah ada, tidak diunduh ulang ($(du -h "$ROLLBACK_LOCAL" | cut -f1))"
        else
            ssh -o BatchMode=yes "$VM_HOST" "docker save '$RUNNING_IMAGE'" | gzip -1 > "$ROLLBACK_LOCAL"
            gzip -t "$ROLLBACK_LOCAL" || die "backup image korup"
            ok "$(du -h "$ROLLBACK_LOCAL" | cut -f1) terunduh dan valid"
        fi
        ROLLBACK_IMAGE_TAR="$REMOTE_DIR/.rollback-image.tar.gz"
        step "Titip rollback juga di VM (aman kalau WSL mati di tengah jalan)"
        if ssh -o BatchMode=yes "$VM_HOST" "docker save '$RUNNING_IMAGE' | gzip -1 > '$ROLLBACK_IMAGE_TAR'"; then
            VM_TAR_MB="$(ssh -o BatchMode=yes "$VM_HOST" "du -m '$ROLLBACK_IMAGE_TAR' | cut -f1")"
            if [ "${VM_TAR_MB:-0}" -lt 100 ]; then
                die "rollback di VM terlalu kecil (${VM_TAR_MB} MB) — ruang mungkin habis. Batalkan."
            fi
            ok "rollback di VM: ${VM_TAR_MB} MB"
        else
            die "gagal menitip rollback di VM; tidak melepas image lama tanpa jaring pengaman.
    Kosongkan ruang dulu (docker image prune -a) lalu jalankan ulang."
        fi
    fi
    step "Lepas image lama di VM (hanya aman karena deploy akan menyusul)"
    ssh -o BatchMode=yes "$VM_HOST" "
        cd '$REMOTE_DIR'
        docker compose stop kimai >/dev/null 2>&1 || true
        docker rm -f $CONTAINER >/dev/null 2>&1 || true
        docker rmi '$RUNNING_IMAGE' >/dev/null 2>&1 || true
        df -Pk / | awk 'NR==2{printf \"    sisa setelah lepas: %d MB\n\", \$4/1024}'
    "
fi

if [ "$ALREADY_LOADED" = "0" ]; then
    step "Streaming image ke $VM_HOST"
    DEPLOY_STARTED=1
    docker save "$IMAGE" | gzip -1 | ssh -o BatchMode=yes "$VM_HOST" 'gunzip | docker load'
    LOADED_ID="$(ssh -o BatchMode=yes "$VM_HOST" "docker image inspect '$IMAGE' --format '{{.Id}}'" | cut -d: -f2)"
    [ "$LOADED_ID" = "$IMAGE_ID" ] || die "id image di VM (${LOADED_ID:0:12}) beda dengan hasil build (${IMAGE_ID:0:12})"
    ok "image di VM cocok dengan hasil build run ini: ${LOADED_ID:0:12}"
    info "catatan: ID hanya bermakna dalam satu run — docker build tidak reproducible"
    info "(attestation manifest + timestamp), jadi build ulang memang beda ID"
fi

if [ "$NO_DEPLOY" = "1" ]; then
    step "Selesai (--no-deploy)"
    info "image $IMAGE sudah di VM, compose tidak diubah"
    exit 0
fi

# ---------------------------------------------------------------- deploy ---
step "Update compose"
ROLLBACK_COMPOSE="docker-compose.yml.bak-rebuild-$(date +%F-%H%M%S)"
ssh -o BatchMode=yes "$VM_HOST" "
cd '$REMOTE_DIR'
cp docker-compose.yml '$ROLLBACK_COMPOSE'
python3 - <<PY
import re, sys

SERVICE = 'kimai'
IMAGE = '$IMAGE'
p = 'docker-compose.yml'
lines = open(p).read().splitlines(True)

# Temukan blok service lewat indentasi, bukan lewat pola nama image.
# Regex lama (r'image:\s*\S+kimai') gagal untuk image yang diawali "kimai",
# sehingga update dari image custom selalu ditolak.
svc = re.compile(r'^(\s*)' + SERVICE + r':\s*$')
start = None
for i, line in enumerate(lines):
    m = svc.match(line.rstrip('\n'))
    if m:
        start = i
        svc_indent = len(m.group(1))
        break
if start is None:
    sys.exit('service ' + SERVICE + ' tidak ditemukan')

end = len(lines)
for j in range(start + 1, len(lines)):
    raw = lines[j]
    if not raw.strip() or raw.lstrip().startswith('#'):
        continue
    indent = len(raw) - len(raw.lstrip())
    if indent <= svc_indent:
        end = j
        break

img_idx = None
for j in range(start + 1, end):
    if re.match(r'^\s*image:', lines[j]):
        img_idx = j
        break
if img_idx is None:
    sys.exit('baris image tidak ditemukan di service ' + SERVICE)

env_indent = re.match(r'^(\s*)', lines[img_idx]).group(1)
lines[img_idx] = env_indent + 'image: ' + IMAGE + '\n'

# pull_policy: never tepat setelah image, hanya sekali
has_policy = any(re.match(r'^\s*pull_policy:', lines[j]) for j in range(start + 1, end))
if not has_policy:
    lines.insert(img_idx + 1, env_indent + 'pull_policy: never\n')

open(p, 'w').write(''.join(lines))
print('compose diperbarui')
PY
grep -E 'image:|pull_policy:' docker-compose.yml | sed 's/^/    /'
grep -c 'patch/' docker-compose.yml | sed 's/^/    sisa baris patch: /'
docker compose config >/dev/null && echo '    compose valid'
"
ok "compose diperbarui, backup: $ROLLBACK_COMPOSE"

step "compose up -d dan tunggu healthy"
ssh -o BatchMode=yes "$VM_HOST" "cd '$REMOTE_DIR' && docker compose up -d" >/dev/null
for i in $(seq 1 45); do
    S="$(ssh -o BatchMode=yes "$VM_HOST" "docker inspect $CONTAINER --format '{{.State.Health.Status}}' 2>/dev/null" || echo missing)"
    printf '\r         t+%3ss  %-12s' "$((i*10))" "$S"
    [ "$S" = "healthy" ] && { printf '\n'; break; }
    [ "$i" = "45" ] && { printf '\n'; die "container tidak healthy setelah 450s"; }
    sleep 10
done

# ------------------------------------------------------------ verifikasi ---
step "Verifikasi akhir di VM"
ssh -o BatchMode=yes "$VM_HOST" "
set -e
printf '    image:        '; docker inspect $CONTAINER --format '{{.Config.Image}}'
printf '    health:       '; docker inspect $CONTAINER --format '{{.State.Health.Status}}'
printf '    mounts:       '; docker inspect $CONTAINER --format '{{range .Mounts}}{{.Destination}} {{end}}'
printf '    login http:   '; curl -s -o /dev/null -w '%{http_code}\n' -m 10 http://127.0.0.1:8001/en/login
OLD_BUNDLE=\$(docker exec $CONTAINER sh -c 'ls /opt/kimai/public/build/app.*.js | head -1' | xargs basename)
printf '    bundle:       '; echo \"\$OLD_BUNDLE\"
printf '    sri:          '
curl -s http://127.0.0.1:8001/en/login -o /tmp/l.html
SR=\"\$(grep -o 'integrity=\"sha384-[^\"]*\"' /tmp/l.html | head -1 | cut -d'\"' -f2)\"
JS=\"\$(grep -oE '/build/app\.[a-f0-9]+\.js' /tmp/l.html | head -1)\"
calc=\"sha384-\$(curl -s http://127.0.0.1:8001\$JS | openssl dgst -sha384 -binary | base64)\"
[ \"\$SR\" = \"\$calc\" ] && echo \"cocok (\$JS)\" || { echo MISMATCH; exit 1; }
printf '    data:         '
docker exec kimai-db sh -c 'mariadb -ukimai -p\"\$MYSQL_PASSWORD\" kimai -N -e \"SELECT CONCAT(COUNT(*),\\\" timesheet\\\") FROM kimai2_timesheet; SELECT CONCAT(COUNT(*),\\\" user\\\") FROM kimai2_users;\"' | tr '\n' ' '
echo
printf '    disk:         '; df -h / | awk 'NR==2{print \$4\" sisa (\"\$5\")}'
"
ok "deploy selesai"

step "Ringkasan"
info "versi     : $VERSION"
info "image     : $IMAGE (${IMAGE_ID:0:12})"
info "branch    : $BRANCH"
info "compose   : backup $ROLLBACK_COMPOSE"
[ -n "${ROLLBACK_LOCAL:-}" ] && info "rollback  : $ROLLBACK_LOCAL"
info "akses     : http://localhost:8001 (Windows) / http://<IP_TAILSCALE>:8001 (tailnet)"
printf '\n'
ok "selesai"
