"""Projížďka autem (doplněk): z dat silnic (Overture, stejný graf jako trasy autobusů) vyrobí pro prohlížeč síť silnic.

Prohlížeč dostane uzly [lat, lon] a hrany [a, b] (zhuštěné po ~20 m) a bod startu. Auto se po síti pohybuje volně
(řízení šipkami), ale nevyjede dál než pár metrů od osy silnice. Konfigurace: assets/doplnky/jizda.json
({"start": [lat, lon], "enabled": true}); bez souboru se doplněk nezapne.
"""
from __future__ import annotations

import json
from pathlib import Path
from typing import Any


def build_overlay(ctx: dict[str, Any]) -> dict[str, Any] | bool:
    f = ctx['data_file']
    if not f.is_file():
        return False
    raw = json.loads(f.read_text(encoding='utf-8'))
    if raw.get('enabled', True) is False:
        return False
    root = Path(ctx['assets_dir']).resolve().parent
    seg = next((p for p in (root / 'data_all/segment.parquet', root / 'data/segment.parquet') if p.is_file()), None)
    if seg is None:
        print('jízda: chybí data_all/segment.parquet (silnice), doplněk se vypíná')
        return False
    import geo, road_route
    g = road_route.Graph(str(seg))
    half = float(ctx['mesto'].get('polovina', 1150.0)) if isinstance(ctx.get('mesto'), dict) else None
    # jen sjízdná síť: největší souvislá komponenta (osamocené kousky by auto nikam nedovedly), ale start si vybere hráč jen v ní
    n = len(g.xy)
    comp, c = [-1] * n, 0
    for s in range(n):
        if comp[s] >= 0: continue
        st = [s]; comp[s] = c
        while st:
            u = st.pop()
            for v, _ in g.adj[u]:
                if comp[v] < 0: comp[v] = c; st.append(v)
        c += 1
    sizes = [comp.count(i) for i in range(c)]
    keep = {i for i, sz in enumerate(sizes) if sz >= 30}            # komponenty aspoň ~600 m silnic
    new, order = {}, []
    for i in range(n):
        if comp[i] in keep: new[i] = len(order); order.append(i)
    nodes = []
    for i in order:
        lon, lat = geo.to_lonlat(*g.xy[i])
        nodes.append([round(float(lat), 6), round(float(lon), 6)])
    edges = sorted({(min(new[a], new[b]), max(new[a], new[b])) for a in order for b, _ in g.adj[a] if b in new})
    start = raw.get('start')
    print(f'jízda: {len(nodes)} uzlů, {len(edges)} hran silniční sítě')
    return {'uzly': nodes, 'hrany': [list(e) for e in edges], 'start': start, 'nazev': raw.get('nazev', 'Projet se městem')}
