#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
git ls-files -z | while IFS= read -r -d '' item; do
  case "$item" in
    config/config.example.php|storage/.gitkeep) ;;
    config/*|storage/*|.env|*/.env|*.wfb|*.key|*.pem|*.log|*.zip|*.bundle|*.bak) echo "Unexpected tracked file: $item"; exit 1 ;;
  esac
done
find app public lang config -type f -name '*.php' -print0 | xargs -0 -n1 php -l
find app public -type f -name '*.js' -print0 | xargs -0 -n1 node --check
php -r '
$en=require "lang/en.php";
foreach(["zh","it"] as $lang){
  $items=require "lang/$lang.php";
  if(array_diff_key($items,$en)||array_diff_key($en,$items))exit(1);
}
echo count($en)." keys per language\n";'
php tools/test_updates.php
