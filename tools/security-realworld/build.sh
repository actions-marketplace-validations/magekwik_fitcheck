#!/bin/sh
# Builds the real-world benchmark stores: for each case in cases.tsv, the vulnerable and the fixed
# release of an open-source extension under app/code, in WORK/stores/<case>-vuln and -fixed.
#
#   tools/security-realworld/build.sh WORK [CASES]
#
# CASES defaults to cases.tsv (the tuning set); cases-heldout.tsv is the held-out set.
# Columns of cases.tsv: case, GitHub repo, module folder in the repo, vulnerable tag, fixed tag,
# advisories. Each repo's licence was checked before it was added (docs/security-benchmark.md).
set -e
work=${1:?usage: build.sh WORK [CASES]}
cases=${2:-cases.tsv}
here=$(cd "$(dirname "$0")" && pwd)
mkdir -p "$work/repos" "$work/stores"
tab=$(printf '\t')
while IFS="$tab" read -r id repo sub vuln fixed adv; do
  src="$work/repos/$(echo "$repo" | tr / _)"
  [ -d "$src" ] || git clone -q --filter=blob:none "https://github.com/$repo.git" "$src"
  for kind in vuln fixed; do
    tag=$vuln; [ "$kind" = fixed ] && tag=$fixed
    store="$work/stores/$id-$kind"; rm -rf "$store"; mkdir -p "$store/app/etc" "$store/tmp"
    git -C "$src" archive "$tag" $( [ "$sub" = . ] || echo "$sub" ) | tar -x -C "$store/tmp"
    mod="$store/tmp"; [ "$sub" = . ] || mod="$store/tmp/$sub"
    # A Composer-layout module (registration.php pointing at src/) is moved to the app/code layout.
    if grep -q "__DIR__ . '/src'" "$mod/registration.php" 2>/dev/null; then
      name=$(grep -oE "'[A-Za-z0-9]+_[A-Za-z0-9]+'" "$mod/registration.php" | head -1)
      mv "$mod/src" "$store/src" && rm -rf "$store/tmp" && mkdir "$store/tmp" && mv "$store/src" "$store/tmp/mod" && mod="$store/tmp/mod"
      printf "<?php\n\\\\Magento\\\\Framework\\\\Component\\\\ComponentRegistrar::register(\\\\Magento\\\\Framework\\\\Component\\\\ComponentRegistrar::MODULE, %s, __DIR__);\n" "$name" > "$mod/registration.php"
    fi
    name=$(grep -oE "'[A-Za-z0-9]+_[A-Za-z0-9]+'" "$mod/registration.php" | head -1 | tr -d "'")
    mkdir -p "$store/app/code/${name%%_*}"
    mv "$mod" "$store/app/code/${name%%_*}/${name#*_}"
    rm -rf "$store/tmp"
    printf "<?php\nreturn ['modules' => ['%s' => 1]];\n" "$name" > "$store/app/etc/config.php"
    echo '{"content-hash": "fixture", "packages": [], "packages-dev": []}' > "$store/composer.lock"
    echo "$id-$kind: $tag, $name"
  done
done < "$here/$cases"
