#!/bin/bash
set -euo pipefail
export REPORTER=$(realpath "$(dirname "$0")/../src/UpdatePlan.php")
export HOME=$(mktemp -d)
trap 'rm -rf -- "$HOME"' EXIT
cd "$HOME"
export PATH="$HOME:$PATH"
mkdir node_modules
echo '{}' >package.json
echo '{}' >package-lock.json
cat >npm <<'EOF'
#!/bin/bash
set -eu
me=$(basename "$0")
if [[ "$1" == audit ]]; then echo '{"advisories":{}}'; exit; fi
touch "$me.ready"
for i in {1..100}; do
    [[ -f composer.ready && -f npm.ready ]] && break
    sleep .05
done
[[ -f composer.ready && -f npm.ready ]] || exit 3
if [[ $me == composer ]]; then
    echo 'Nothing to modify in lock file'
else
    [[ " $* " == *" --prefer-$EXPECTED "* ]] || exit 4
    echo '{"changed":0}'
fi
EOF
chmod +x npm
ln -s npm composer
php <<'PHP'
<?php
require getenv('REPORTER');
$input = ['composer'=>[['name'=>'a/b','version'=>'1']], 'npm'=>[['name'=>'lib','version'=>'1']]];
foreach (['online','offline','online','online'] as $i=>$mode) {
    if ($i === 2) touch(glob('.cache/project-reporter/npm-*')[0],time()-901);
    if ($i === 3) file_put_contents('package.json','{ }');
    putenv("EXPECTED=$mode");
    $plan = Uniquexor\ProjectReporter\UpdatePlan::collect(getcwd(), $input);
    if (!empty($plan['plan_errors'])) throw new Exception(json_encode($plan['plan_errors']));
    foreach (['composer','npm'] as $name) unlink("$name.ready");
}
echo "Parallel reporting OK\n";
PHP
