#!/bin/bash
# Balise un .docx de l'étude selon une spécification JSON — voir README.md.
#   tools/baliser-word/baliser.sh <source.docx> <cible.docx> <spec.json>
set -e
ICI="$(cd "$(dirname "$0")" && pwd)"
python -I -X utf8 "$ICI/exact.py" "$1" "$3"
powershell -NoProfile -ExecutionPolicy Bypass -File "$(cygpath -w "$ICI/baliser.ps1")" \
  -Source "$(cygpath -w "$1")" -Cible "$(cygpath -w "$2")" -Spec "$(cygpath -w "${3%.json}.exact.json")"
rm -f "${3%.json}.exact.json"
