#!/bin/sh
# Připraví site/api/ s PHP hlášením (po build_html.py). Nastavení: v mesto.json "hlaseni": true, "hlaseni_api": "api/report.php".
set -e
mkdir -p site/api
cp hlaseni_php/lib.php hlaseni_php/report.php hlaseni_php/visit.php hlaseni_php/admin.php hlaseni_php/stat.php site/api/
sed -e 's#`/api/admin/list?min=#`admin.php?a=list\&min=#' -e "s#'/api/admin/status'#'admin.php?a=status'#" -e 's#`/api/admin/detail?target=#`admin.php?a=detail\&target=#' hlaseni/admin.html > site/api/admin_ui.html
rm -f site/admin.html
echo "hotovo: site/api/ (nahrajte složku api na hosting)"
# hra Najdeš to? v režimu server (assets/doplnky.json "server_data_out": "site/api/data_najdi/…"): cíle a databáze v chráněné složce
# (IIS nečte .htaccess, proto web.config, který zakáže stažení všech souborů)
if [ -d site/api/data_najdi ]; then
  printf '%s' '<?xml version="1.0" encoding="UTF-8"?><configuration><system.webServer><security><requestFiltering><fileExtensions allowUnlisted="false"><add fileExtension=".php" allowed="false" /></fileExtensions></requestFiltering></security></system.webServer></configuration>' > site/api/data_najdi/web.config
  [ -f site/api/config.php ] || printf '%s\n' '<?php' "return ['targets_file' => __DIR__ . '/data_najdi/najdi_to.targets.json', 'db_path' => __DIR__ . '/data_najdi/najdi_to.sqlite', 'trust_proxy' => false];" > site/api/config.php
  echo "hotovo: site/api/data_najdi/ (Najdeš to?, chráněno web.config)"
fi
