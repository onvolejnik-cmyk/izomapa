// Doplněk „Projížďka autem“: volná jízda po silnicích města. Řízení šipkami nebo WASD (na telefonu tlačítka na obrazovce).
// Silnice jsou síť úseček z dat mapy (overlay_hook.py); auto se pohybuje volně, ale držíme ho na silnici (nejvýš ~4,5 m od osy)
// a mírně ho stáčíme podél ní. Kamera auto sleduje. Auto je kvádrové vozidlo kreslené jako ostatní vozidla mapy
// (48 směrů, stínování sluncem, obrys), za domy a stromy se schovává. Jde o hru, ne o živý provoz.
(() => {
  const ID = 'jizda';
  const Izomapa = window.Izomapa;
  if (!Izomapa) return;
  let unsubFrame = null, unsubClick = null, ui = null, onKey = null, onKeyUp = null;

  const NDIR = 48;
  const SUNV = (() => { const v = [0.38, -0.68, 0.62], n = Math.hypot(...v); return v.map((q) => q / n); })();
  const lit = (rgb, d) => { const f = (0.62 + 0.42 * Math.max(0, d)) / 0.88; return `rgb(${rgb.map((q) => Math.min(255, Math.round(q * f))).join(',')})`; };
  const LEN = 4.2, WID = 1.8;                     // m
  const ROAD = 4.5, MAXV = 15, ACC = 7, BRK = 14, DRAG = 2.2;

  Izomapa.registerPlugin(ID, {
    onInit(api) {
      const D = api.getPluginData(ID);
      if (!D || !D.uzly || !D.hrany) return;
      const toImg = api.toImg, gz = api.gz;
      const N = D.uzly.map((q) => api.latLonToWorld(q[0], q[1]));
      // prostorová mřížka úseček
      const CELL = 40, grid = new Map(), key = (i, j) => i * 100003 + j;
      D.hrany.forEach(([a, b], e) => {
        const [ax, ay] = N[a], [bx, by] = N[b];
        const i0 = Math.floor((Math.min(ax, bx) - ROAD) / CELL), i1 = Math.floor((Math.max(ax, bx) + ROAD) / CELL);
        const j0 = Math.floor((Math.min(ay, by) - ROAD) / CELL), j1 = Math.floor((Math.max(ay, by) + ROAD) / CELL);
        for (let i = i0; i <= i1; i++) for (let j = j0; j <= j1; j++) { const k = key(i, j); if (!grid.has(k)) grid.set(k, []); grid.get(k).push(e); }
      });
      // nejbližší bod silnice: [vzdálenost, x, y, směr úseku (rad)] nebo null
      function nearest(x, y, hx, hy) {
        const list = grid.get(key(Math.floor(x / CELL), Math.floor(y / CELL)));
        if (!list) return null;
        let best = null;
        for (const e of list) {
          const [a, b] = D.hrany[e], [ax, ay] = N[a], [bx, by] = N[b], dx = bx - ax, dy = by - ay, l2 = dx * dx + dy * dy || 1e-9;
          const t = Math.max(0, Math.min(1, ((x - ax) * dx + (y - ay) * dy) / l2)), px = ax + dx * t, py = ay + dy * t, d = Math.hypot(x - px, y - py);
          // při shodě vzdáleností (křižovatka) vyhrává úsek, který míří stejně jako auto
          const al = Math.abs(dx * hx + dy * hy) / Math.sqrt(l2);
          const score = d - al * 0.8;
          if (!best || score < best.score) best = { score, d, x: px, y: py, ang: Math.atan2(dy, dx) };
        }
        return best && best.d <= ROAD ? best : null;
      }
      // start: nejbližší uzel k zadanému bodu (jinak střed sítě)
      let sx0, sy0;
      {
        const s = D.start ? api.latLonToWorld(D.start[0], D.start[1]) : N[Math.floor(N.length / 2)];
        let bi = 0, bd = 1e18;
        N.forEach((q, i) => { const d = Math.hypot(q[0] - s[0], q[1] - s[1]); if (d < bd) { bd = d; bi = i; } });
        [sx0, sy0] = N[bi];
      }
      const car = { x: sx0, y: sy0, a: 0, v: 0, on: false, steer: 0 };
      { // počáteční směr podle okolní silnice
        const n0 = nearest(sx0, sy0, 1, 0); if (n0) car.a = n0.ang;
      }
      const keys = {};
      const SPR = new Map();
      function sprite(dir) {
        if (SPR.has(dir)) return SPR.get(dir);
        const a = dir / NDIR * Math.PI * 2, fx = Math.cos(a), fy = Math.sin(a), sxv = -fy, syv = fx;
        const O = toImg(0, 0, 0), R = (s, t, h) => { const p = toImg(fx * s + sxv * t, fy * s + syv * t, h); return [p[0] - O[0], p[1] - O[1]]; };
        const faces = [], vis = (nx, ny) => nx + ny < 0, sun = (nx, ny, nz) => nx * SUNV[0] + ny * SUNV[1] + nz * SUNV[2];
        let order = 0;
        const box = (s0, s1, t0, t1, z0, z1, rgb, top) => {
          for (const [nx, ny, P0, P1] of [[fx, fy, [s1, t0], [s1, t1]], [-fx, -fy, [s0, t1], [s0, t0]], [sxv, syv, [s1, t1], [s0, t1]], [-sxv, -syv, [s0, t0], [s1, t0]]])
            if (vis(nx, ny)) faces.push([[R(P0[0], P0[1], z0), R(P1[0], P1[1], z0), R(P1[0], P1[1], z1), R(P0[0], P0[1], z1)], lit(rgb, sun(nx, ny, 0)), z0, order]);
          faces.push([[R(s0, t0, z1), R(s1, t0, z1), R(s1, t1, z1), R(s0, t1, z1)], lit(top || rgb, sun(0, 0, 1)), z1, order++]);
        };
        const l = LEN / 2, w = WID / 2, BODY = [196, 38, 40], GL = [70, 86, 106], TY = [26, 26, 28], BUMP = [60, 60, 64], LIGHT = [250, 235, 170], TAIL = [210, 40, 40];
        for (const s of [l - 0.85, -l + 0.85]) for (const e of [-1, 1]) box(s - 0.32, s + 0.32, e * w - 0.02, e * w * 0.82, 0, 0.62, TY);   // kola
        box(-l, l, -w, w, 0.3, 0.95, BODY);                                       // karoserie
        box(l - 0.02, l + 0.06, -w * 0.8, -w * 0.4, 0.5, 0.75, LIGHT); box(l - 0.02, l + 0.06, w * 0.4, w * 0.8, 0.5, 0.75, LIGHT);   // světla vpředu
        box(-l - 0.06, -l + 0.02, -w * 0.8, -w * 0.4, 0.5, 0.75, TAIL); box(-l - 0.06, -l + 0.02, w * 0.4, w * 0.8, 0.5, 0.75, TAIL);   // vzadu
        box(l - 0.1, l + 0.04, -w, w, 0.3, 0.45, BUMP);
        box(-l * 0.5, l * 0.45, -w * 0.88, w * 0.88, 0.95, 1.5, GL, BODY);       // kabina se skly a střechou
        box(-l * 0.5 + 0.1, l * 0.45 - 0.1, -w * 0.9, w * 0.9, 1.5, 1.56, BODY);
        faces.sort((p, q) => p[2] - q[2] || p[3] - q[3]);
        let x0 = 1e9, y0 = 1e9, x1 = -1e9, y1 = -1e9;
        for (const [pts] of faces) for (const [x, y] of pts) { x0 = Math.min(x0, x); y0 = Math.min(y0, y); x1 = Math.max(x1, x); y1 = Math.max(y1, y); }
        x0 = Math.floor(x0) - 1; y0 = Math.floor(y0) - 1;
        const cw = Math.ceil(x1) - x0 + 2, chh = Math.ceil(y1) - y0 + 2, cv = document.createElement('canvas'); cv.width = cw; cv.height = chh;
        const g = cv.getContext('2d');
        for (const [pts, fill] of faces) { g.fillStyle = fill; g.beginPath(); pts.forEach(([x, y], i) => (i ? g.lineTo(x - x0, y - y0) : g.moveTo(x - x0, y - y0))); g.closePath(); g.fill(); }
        const im = g.getImageData(0, 0, cw, chh), d = im.data, solid = new Uint8Array(cw * chh);
        for (let i = 0; i < cw * chh; i++) { solid[i] = d[i * 4 + 3] >= 110 ? 1 : 0; d[i * 4 + 3] = solid[i] ? 255 : 0; }
        for (let y = 0; y < chh; y++) for (let x = 0; x < cw; x++) {
          const i = y * cw + x; if (solid[i]) continue;
          if ((x > 0 && solid[i - 1]) || (x < cw - 1 && solid[i + 1]) || (y > 0 && solid[i - cw]) || (y < chh - 1 && solid[i + cw])) d.set([27, 28, 34, 255], i * 4);
        }
        g.putImageData(im, 0, 0);
        const spr = { c: cv, x0, y0 }; SPR.set(dir, spr); return spr;
      }

      // ovládání na obrazovce
      ui = document.createElement('div');
      ui.style.cssText = 'position:fixed;z-index:40;left:50%;transform:translateX(-50%);bottom:calc(10px + env(safe-area-inset-bottom,0px));font:14px system-ui,sans-serif;user-select:none;-webkit-user-select:none;touch-action:none';
      const btnCss = 'background:rgba(24,26,32,.88);color:#f2f2ee;border:1px solid #556;border-radius:8px;padding:9px 14px;font:inherit;cursor:pointer';
      const start = document.createElement('button'); start.type = 'button'; start.textContent = D.nazev || 'Projet se městem'; start.style.cssText = btnCss;
      const panel = document.createElement('div'); panel.hidden = true;
      panel.style.cssText = 'display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap';
      const pad = (txt, k) => {
        const b = document.createElement('button'); b.type = 'button'; b.textContent = txt; b.style.cssText = btnCss + ';width:56px;height:56px;font-size:22px;padding:0';
        const on = (e) => { keys[k] = true; e.preventDefault(); }, off = (e) => { keys[k] = false; e.preventDefault(); };
        b.addEventListener('pointerdown', on); b.addEventListener('pointerup', off); b.addEventListener('pointerleave', off); b.addEventListener('pointercancel', off);
        return b;
      };
      const left = document.createElement('div'); left.style.cssText = 'display:flex;gap:8px'; left.append(pad('◀', 'L'), pad('▶', 'R'));
      const right = document.createElement('div'); right.style.cssText = 'display:flex;gap:8px'; right.append(pad('▲', 'U'), pad('▼', 'D'));
      const stop = document.createElement('button'); stop.type = 'button'; stop.textContent = 'Konec jízdy'; stop.style.cssText = btnCss;
      const touch = matchMedia('(pointer: coarse)').matches || innerWidth <= 640;
      const hint = document.createElement('div');
      hint.style.cssText = 'display:flex;gap:10px;align-items:center;background:rgba(24,26,32,.85);color:#e9e6dc;padding:5px 9px;border-radius:6px;font-size:12px';
      const hintTxt = document.createElement('span'); hintTxt.textContent = 'Šipky nebo W A S D: plyn, brzda, zatáčení'; hintTxt.hidden = touch;
      const speed = document.createElement('b'); speed.style.cssText = 'color:#f2c66d;font-size:14px;min-width:4.5em';
      stop.style.cssText = btnCss + ';padding:6px 10px;margin-left:auto;font-size:13px';
      hint.append(hintTxt, speed, stop);
      panel.style.cssText = 'display:flex;gap:10px;align-items:flex-end;justify-content:space-between;width:100%';
      panel.append(left, right);
      const col = document.createElement('div'); col.style.cssText = 'display:flex;flex-direction:column;gap:8px;align-items:stretch';
      col.append(hint, panel); panel.hidden = !touch;
      if (touch) ui.style.cssText += ';left:10px;right:70px;transform:none;bottom:calc(84px + env(safe-area-inset-bottom,0px))';
      ui.append(start, col); col.hidden = true;
      document.body.appendChild(ui);
      const KEYMAP = { ArrowUp: 'U', KeyW: 'U', ArrowDown: 'D', KeyS: 'D', ArrowLeft: 'L', KeyA: 'L', ArrowRight: 'R', KeyD: 'R' };
      onKey = (e) => {
        const k = KEYMAP[e.code]; if (!car.on || !k) return;
        if (/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement?.tagName || '')) return;
        keys[k] = e.type === 'keydown'; e.preventDefault(); e.stopImmediatePropagation();
      };
      window.addEventListener('keydown', onKey, true); window.addEventListener('keyup', onKey, true);
      let zoomSet = false, foldOpened = false;
      const begin = () => {
        car.on = true; car.v = 0; zoomSet = false; start.hidden = true; col.hidden = false;
        api.setClickCapture(true);
        const fold = document.getElementById('fold'); if (fold && fold.getAttribute('aria-expanded') === 'true') { foldOpened = true; fold.click(); }   // zasunout panel, ať nepřekáží
        const n = nearest(car.x, car.y, Math.cos(car.a), Math.sin(car.a)); if (n) { car.x = n.x; car.y = n.y; car.a = n.ang; }
      };
      const end = () => { car.on = false; const fold = document.getElementById('fold'); if (foldOpened && fold && fold.getAttribute('aria-expanded') === 'false') fold.click(); foldOpened = false; for (const k in keys) keys[k] = false; start.hidden = false; col.hidden = true; api.setClickCapture(false); };
      start.addEventListener('click', begin); stop.addEventListener('click', end);
      unsubClick = api.onMapClick(() => car.on, { priority: 20 });

      let lastT = 0;
      unsubFrame = api.onFrame((ctx, view) => {
        const now = performance.now(), dt = Math.min(0.05, Math.max(0, (now - lastT) / 1000)); lastT = now;
        if (!car.on) return;
        // fyzika
        const up = keys.U ? 1 : 0, dn = keys.D ? 1 : 0, st = (keys.R ? 1 : 0) - (keys.L ? 1 : 0);
        if (up) car.v += ACC * dt; else if (dn) car.v -= (car.v > 0 ? BRK : ACC * 0.6) * dt; else car.v -= Math.sign(car.v) * Math.min(Math.abs(car.v), DRAG * dt);
        car.v = Math.max(-MAXV * 0.3, Math.min(MAXV, car.v));
        // otáčení bere ohled na rychlost; doprava = po směru hodinových ručiček (svět: x východ, y sever)
        car.a -= st * 1.9 * dt * Math.min(1, Math.abs(car.v) / 3.5) * Math.sign(car.v || 1);
        const hx = Math.cos(car.a), hy = Math.sin(car.a);
        let nx = car.x + hx * car.v * dt, ny = car.y + hy * car.v * dt;
        let n = nearest(nx, ny, hx, hy);
        if (!n) {                                      // mimo silnici: zastav, zkus aspoň vzít směr po silnici
          const c = nearest(car.x, car.y, hx, hy);
          car.v *= 0.6; if (Math.abs(car.v) < 0.5) car.v = 0;
          if (c) { const dx = c.x - car.x, dy = c.y - car.y; car.x += dx * Math.min(1, 4 * dt); car.y += dy * Math.min(1, 4 * dt); }
        } else {
          // jemné přitažení k ose a ke směru silnice (jen když jedeme a směr je podobný)
          const pull = Math.min(1, 2.5 * dt);
          nx += (n.x - nx) * pull * (n.d > 1.4 ? 1 : 0.3); ny += (n.y - ny) * pull * (n.d > 1.4 ? 1 : 0.3);
          let da = ((n.ang - car.a + Math.PI * 3) % (Math.PI * 2)) - Math.PI;
          if (Math.abs(da) > Math.PI / 2) da = ((da + Math.PI * 3) % (Math.PI * 2)) - Math.PI;   // silnice je obousměrná
          if (Math.abs(da) < 0.7 && !st && Math.abs(car.v) > 1) car.a += da * Math.min(1, 2.2 * dt);
          car.x = nx; car.y = ny;
        }
        // kamera
        const [ix, iy] = toImg(car.x, car.y, gz(car.x, car.y));
        if (!zoomSet && view.sx > 0) { zoomSet = true; const z = api.getView().zoom; api.panTo(ix, iy, z * (3.2 / view.sx), false); }
        else api.panTo(ix, iy, undefined, false);
        speed.textContent = `${Math.round(Math.abs(car.v) * 3.6)} km/h`;
        // kreslení
        const dir = ((Math.round(car.a / (Math.PI * 2) * NDIR) % NDIR) + NDIR) % NDIR, spr = sprite(dir), z = gz(car.x, car.y);
        if (api.drawOccluded) api.drawOccluded(spr.c, ix + spr.x0, iy + spr.y0, spr.c.width, spr.c.height, car.x, car.y, z, view);
        else ctx.drawImage(spr.c, Math.round(view.ox + (ix + spr.x0) * view.sx), Math.round(view.oy + (iy + spr.y0) * view.sx), Math.round(spr.c.width * view.sx), Math.round(spr.c.height * view.sx));
        if (view.night > 0.4) {                       // světla před autem
          const p = toImg(car.x + hx * 9, car.y + hy * 9, z), X = view.ox + p[0] * view.sx, Y = view.oy + p[1] * view.sx, r = 22 * view.sx;
          const g = ctx.createRadialGradient(X, Y, 0, X, Y, r); g.addColorStop(0, 'rgba(255,240,180,.35)'); g.addColorStop(1, 'rgba(255,240,180,0)');
          ctx.fillStyle = g; ctx.fillRect(X - r, Y - r, 2 * r, 2 * r);
        }
      }, { layer: 'world' });
    },
    onDestroy() {
      if (unsubFrame) unsubFrame(); if (unsubClick) unsubClick(); if (ui) ui.remove();
      if (onKey) { window.removeEventListener('keydown', onKey, true); window.removeEventListener('keyup', onKey, true); }
    },
  });
})();
