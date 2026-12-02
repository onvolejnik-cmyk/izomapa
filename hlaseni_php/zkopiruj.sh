#!/bin/sh
# Připraví site/api/ s PHP hlášením (po build_html.py). Nastavení: v mesto.json "hlaseni": true, "hlaseni_api": "api/report.php".
set -e
mkdir -p site/api
cp hlaseni_php/lib.php hlaseni_php/report.php hlaseni_php/visit.php hlaseni_php/admin.php site/api/
sed -e 's#`/api/admin/list?min=#`admin.php?a=list\&min=#' -e "s#'/api/admin/status'#'admin.php?a=status'#" -e 's#`/api/admin/detail?target=#`admin.php?a=detail\&target=#' hlaseni/admin.html > site/api/admin_ui.html
rm -f site/admin.html
echo "hotovo: site/api/ (nahrajte složku api na hosting)"
