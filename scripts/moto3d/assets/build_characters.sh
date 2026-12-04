#!/usr/bin/env bash
# Rebuilds the neutral rigged characters of the moto3d asset store from the downloads and sha256 sums named in
# characters.build.json. Tools never go into the repository: TOOLS is a folder outside it.
#
#   build_characters.sh <TOOLS> [OUT] [CONFIG]   (CONFIG defaults to characters.build.json; characters.build-1.2.0.json builds the textured 1.2.0 people)
#
# TOOLS/dl/blender/blender-4.5.17-windows-x64.zip, TOOLS/dl/mpfb/add-on-mpfb-v2.0.18.zip and
# TOOLS/dl/mh_system/makehuman_system_assets_cc0.zip must be there (download them from the URLs of the config, no
# account needed); each is checked against its sha256 before use. On Windows the MPFB data paths are long: TOOLS must
# be a short path (a drive letter mapped with "subst M: <folder>" works) or Blender cannot unpack the extension.
# OUT (default TOOLS/out/characters) receives <id>.glb and <id>.rig.json; copy them to
# public/assets/moto3d/assets/characters/ and register them in Moto3DAssetCatalog-1.0.0.json.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TOOLS="${1:?usage: build_characters.sh <TOOLS> [OUT] [CONFIG]}"
OUT="${2:-$TOOLS/out/characters}"
CONFIG="${3:-$HERE/characters.build.json}"
BLENDER_ZIP="$TOOLS/dl/blender/blender-4.5.17-windows-x64.zip"
MPFB_ZIP="$TOOLS/dl/mpfb/add-on-mpfb-v2.0.18.zip"
ASSETS_ZIP="$TOOLS/dl/mh_system/makehuman_system_assets_cc0.zip"
BLENDER_DIR="$TOOLS/blender45"
MPFB_DATA="$BLENDER_DIR/portable/extensions/.user/user_default/mpfb/data"

check() {
    local file="$1" want="$2"
    local got
    got="$(sha256sum "$file" | cut -d' ' -f1)"
    if [ "$got" != "$want" ]; then
        echo "sha256 mismatch: $file ($got, expected $want)" >&2
        exit 1
    fi
}

check "$BLENDER_ZIP" 282b9bfc14065d6341c0d70d83992f80bde09d99e0099bff260c94bbec93803d
check "$MPFB_ZIP" c075b3e9b94b8e5556a5f03f4653602d02ea306de08126e8f55ed6dee28a2dad
check "$ASSETS_ZIP" b542127a8e25547c7c29c19f2d1d2adb9a664c80396ecd694095dbc8028a0107

if [ ! -x "$BLENDER_DIR/blender.exe" ]; then
    unzip -q "$BLENDER_ZIP" -d "$TOOLS"
    mv "$TOOLS/blender-4.5.17-windows-x64" "$BLENDER_DIR"
fi
mkdir -p "$BLENDER_DIR/portable"
if [ ! -d "$BLENDER_DIR/portable/extensions/user_default/mpfb" ]; then
    "$BLENDER_DIR/blender.exe" --command extension install-file -r user_default -e "$MPFB_ZIP"
fi
if [ ! -d "$MPFB_DATA/clothes/male_worksuit01" ]; then
    mkdir -p "$MPFB_DATA"
    unzip -q -o "$ASSETS_ZIP" -d "$MPFB_DATA"
fi

mkdir -p "$OUT"
"$BLENDER_DIR/blender.exe" -b --python "$HERE/build_characters.py" -- "$CONFIG" "$MPFB_DATA" "$OUT"
sha256sum "$OUT"/*.glb "$OUT"/*.rig.json
