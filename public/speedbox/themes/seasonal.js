;(() => {
  const Q = (s) => document.querySelector(s),
    art = Q('#season-fx'),
    air = Q('#season-sky'),
    c = art.getContext('2d'),
    a = air.getContext('2d')
  const symbols = {
    halloween:
      '<path fill="currentColor" stroke="none" d="M1 5Q5 5 9 9l1-3 2 2 2-2 1 3q4-4 8-4-3 2-1 6-4-2-4 3-4-2-6 5-2-7-6-5 0-5-4-3 2-4-1-6"/>',
    yalda:
      '<path d="m10 7-2-4 4 2 4-2-2 4c10 2 7 14-2 14S0 9 10 7Z"/><path d="M8 12h.1m4 1h.1m3 3h.1m-5 1h.1" stroke-width="2.7"/>',
    ramadan:
      '<path d="M20.8 14.5A9 9 0 0 1 9.5 3.3a9.1 9.1 0 1 0 11.3 11.2Z"/><path d="m17 3 1 3 3 1-3 1-1 3-1-3-3-1 3-1Z" fill="currentColor" stroke="none"/>',
    nowruz:
      [0, 72, 144, 216, 288]
        .map((i) => '<path d="M12 11C3 3 14-2 15 5q0 3-3 6Z" transform="rotate(' + i + ' 12 12)"/>')
        .join('') + '<circle cx="12" cy="12" r="2.2" fill="#ffd484" stroke="none"/>',
    christmas: '<path d="m12 2-5 7h3l-5 5h3l-5 5h18l-5-5h3l-5-5h3Z"/><path d="M12 19v3"/>',
  }
  const { sin, cos, PI } = Math,
    tau = 2 * PI
  let seed = 107,
    rand = () => (seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0) / 4294967296
  const particles = Array.from({ length: 240 }, () => [rand(), rand(), rand(), rand(), rand()])
  const lights = particles
    .slice(0, 62)
    .map(([x, y, z, k]) => [0.309 + (x - 0.5) * (0.045 + y * 0.278), 0.1 + 0.7 * y, z, k])
  const mod = (x, m) => ((x % m) + m) % m
  const mode = document.body.dataset.theme
  let W, H, ratio
  function fit() {
    W = document.documentElement.clientWidth
    H = innerHeight
    ratio = Math.min(1.6, devicePixelRatio, Math.sqrt(3600000 / (W * H)))
    air.width = W * ratio
    air.height = H * ratio
    a.setTransform(ratio, 0, 0, ratio, 0, 0)
  }
  function glow(ctx, x, y, r, col, alpha) {
    ctx.globalAlpha = alpha
    const g = ctx.createRadialGradient(x, y, 0, x, y, r)
    g.addColorStop(0, col)
    g.addColorStop(1, col + '00')
    ctx.fillStyle = g
    ctx.fillRect(x - r, y - r, 2 * r, 2 * r)
  }
  function point(ctx, x, y, r, col, alpha) {
    ctx.fillStyle = col
    ctx.globalAlpha = alpha
    ctx.beginPath()
    ctx.arc(x, y, r, 0, tau)
    ctx.fill()
  }
  function twinkle(ctx, x, y, r, col, alpha) {
    glow(ctx, x, y, r * 2.5, col, alpha * 0.62)
    ctx.fillStyle = col
    ctx.globalAlpha = alpha
    ctx.beginPath()
    ctx.moveTo(x, y - r)
    ctx.quadraticCurveTo(x, y, x + r * 0.75, y)
    ctx.quadraticCurveTo(x, y, x, y + r)
    ctx.quadraticCurveTo(x, y, x - r * 0.75, y)
    ctx.quadraticCurveTo(x, y, x, y - r)
    ctx.fill()
  }
  function petal(ctx, x, y, r, spin, t, alpha) {
    ctx.save()
    ctx.globalAlpha = alpha
    ctx.translate(x, y)
    ctx.rotate(spin * 0.7 + t)
    ctx.scale(r, r * (0.26 + 0.74 * Math.abs(cos(spin + t * 2.5))))
    let g = ctx.createLinearGradient(-1, 0, 1, 0)
    g.addColorStop(0, '#fff3e2')
    g.addColorStop(0.65, '#ffb3c5')
    g.addColorStop(1, '#f9789b')
    ctx.fillStyle = g
    ctx.beginPath()
    ctx.moveTo(1, 0)
    ctx.bezierCurveTo(-0.25, -1.2, -1.4, -0.45, -0.81, 0)
    ctx.bezierCurveTo(-1.45, 0.45, -0.3, 1.05, 1, 0)
    ctx.fill()
    ctx.restore()
  }
  function bat(x, y, s, f) {
    c.save()
    c.translate(x, y)
    c.rotate(-0.15 + 0.08 * sin(f / 7))
    c.scale(s, s)
    c.globalAlpha = 0.93
    c.fillStyle = '#150f24'
    for (let i of [-1, 1]) {
      c.save()
      c.scale(i, 1)
      const shoulder = -0.25 - 0.28 * cos(f),
        tip = -0.16 - 0.68 * cos(f - 0.65)
      c.beginPath()
      c.moveTo(0, 0)
      c.quadraticCurveTo(0.34, shoulder, 0.54, shoulder)
      c.quadraticCurveTo(0.83, tip - 0.07, 1, tip)
      c.quadraticCurveTo(0.68, tip + 0.08, 0.72, tip + 0.26)
      c.quadraticCurveTo(0.49, shoulder + 0.15, 0.43, shoulder + 0.37)
      c.quadraticCurveTo(0.24, 0.02, 0, 0.28)
      c.fill()
      c.restore()
    }
    c.beginPath()
    c.ellipse(0, 0.02, 0.105, 0.2, 0, 0, tau)
    c.fill()
    c.restore()
  }
  function scene(t) {
    c.clearRect(0, 0, 1100, 550)
    const flicker = 0.54 + 0.18 * sin(t * 5.8) + 0.115 * sin(t * 11) + 0.09 * cos(17 * t)
    c.globalCompositeOperation = 'screen'
    if (mode === 'halloween') {
      for (let [x, y, r] of [
        [349, 294, 87],
        [466, 294, 72],
        [395, 372, 141],
        [395, 427, 251],
      ])
        glow(c, x, y, r, '#ff6c10', flicker * 0.85)
      for (let i = 0; i < 14; i++) {
        const [x, y, z] = particles[i]
        c.save()
        c.translate(
          mod(1210 * x - t * (22 + y * 21), 1520) - 190,
          331 + 39 * sin(t * 0.42 + x * 12) + y * 70,
        )
        c.scale(1, 0.23)
        glow(c, 0, 0, 195 + z * 115, '#d8a7ff', 0.12 + 0.04 * sin(i + t))
        c.restore()
      }
      c.globalCompositeOperation = 'source-over'
      for (let i = 0; i < 6; i++) {
        const x = mod((t * 0.127 + 0.3 - i * 0.028) * 1420, 1420) - 150,
          y = 152 - x * 0.07 + sin(i * 16 + t * 2.2) * 20 + 53 * sin(i * 4.3)
        bat(x, y, 13 + i * 2, 22 * t + i * 4)
      }
    } else if (mode === 'yalda') {
      glow(c, 93, 60, 115, '#ff9f15', flicker)
      glow(c, 94, 57, 39, '#ffe996', flicker)
      c.save()
      c.globalAlpha = 0.9
      c.translate(92, 92)
      c.rotate(0.06 * sin(9 * t) + 0.075 * sin(5 * t))
      c.scale(1, 0.81 + flicker * 0.3)
      c.fillStyle = '#fff1b6'
      c.beginPath()
      c.moveTo(-3, -65)
      c.bezierCurveTo(-7, -53, -20, -6, 1, -6)
      c.bezierCurveTo(14, -14, 0, -38, -3, -65)
      c.fill()
      c.restore()
      for (let i = 0; i < 18; i++) {
        const [x, y, z] = particles[i]
        twinkle(
          c,
          165 + 255 * x,
          278 + y * 181,
          5 + z * 10,
          '#ffe298',
          Math.pow((1 + sin(t * 2.7 + i * 1.5)) * 0.5, 11),
        )
      }
    } else if (mode === 'ramadan') {
      glow(c, 263, 358, 174, '#ffae24', flicker * 0.76)
      glow(c, 402, 424, 59, '#ffb538', 0.5 + 0.32 * sin(4 * t))
      glow(c, 575, 82, 101, '#ffde97', 0.22 + 0.16 * sin(t * 1.65))
      for (let i = 0; i < 58; i++) {
        let [x, y, z, k] = particles[i]
        twinkle(
          c,
          317 + 760 * x,
          180 * y,
          2 + z * 6,
          '#fff4c4',
          0.18 + 0.82 * Math.pow(0.5 + 0.5 * sin(1.8 * t + i * 0.7), 5),
        )
      }
      for (let x of [538, 615, 681, 772, 832, 933, 1032])
        for (let i = 0; i < 9; i++) {
          c.globalAlpha = 0.08 + 0.46 * Math.pow(0.5 + 0.5 * cos(i * 9 + 4 * t + x), 3)
          c.fillStyle = '#ffcf73'
          c.fillRect(x + sin(x + t * 3 + i) * 8, 455 + i * 9, 5 + 12 * (0.5 + 0.5 * sin(i + t * 3)), 1.8)
        }
    } else if (mode === 'christmas') {
      for (let [x, y, z, k] of lights) {
        let bright = Math.pow(0.5 + 0.5 * cos(t * (2.5 + z) + 11 * k), 4)
        twinkle(c, x * 1100, y * 550, 4 + z * 12, '#ffdf89', 0.06 + 0.94 * bright)
      }
      twinkle(c, 335, 24, 35 + 14 * sin(t * 3), '#fff0b3', 0.76)
      glow(c, 918, 135, 109, '#ffbf47', 0.1 + 0.21 * flicker)
      for (let i = 0; i < 9; i++)
        twinkle(
          c,
          694 + 40 * i,
          252 - 43 * sin(i * 0.4),
          8,
          '#ffbd55',
          0.4 + 0.39 * cos(3.5 * t + i * 0.6),
        )
    } else if (mode === 'nowruz') {
      glow(c, 387 + 56 * cos(0.8 * t), 44, 340, '#ffeac1', 0.15 + 0.15 * sin(t * 1.6))
      for (let i = 0; i < 7; i++)
        twinkle(
          c,
          686 + i * 21,
          209 + 6 * cos(i),
          10,
          '#fff5c5',
          Math.pow(0.5 + 0.5 * sin(3 * t + i * 1.12), 5),
        )
    }
    c.globalCompositeOperation = 'source-over'
    for (let i = 0; i < 215; i++) {
      let [x, y, z, k, v] = particles[i]
      if (mode === 'nowruz' && i < 34)
        petal(
          c,
          mod(x * 1220 + 37 * t + 65 * sin(1.35 * t + 7 * k), 1220) - 60,
          mod(y * 620 + t * (41 + 89 * z), 620) - 35,
          4 + z * 12,
          k * 8,
          t * (0.53 + v),
          0.65 + 0.34 * v,
        )
      if (mode === 'christmas') {
        let X = mod(x * 1150 + t * 16 + 15 * sin(t + k * 9), 1150) - 25,
          Y = mod(580 * y + t * (37 + 87 * z), 580) - 15
        point(c, X, Y, 0.8 + 3.3 * z * z, '#f9ffff', 0.45 + 0.52 * v)
        if (z > 0.87) glow(c, X, Y, 8, '#ffffff', 0.5)
      }
      if (i < 50 && ['halloween', 'yalda', 'ramadan'].includes(mode)) {
        let X = 1100 * x + 19 * sin(k * 9 + t),
          Y = 570 - mod(570 * y + t * (16 + 46 * z), 590),
          r = 0.75 + 2.3 * v,
          alpha = (0.48 + 0.45 * sin(y + 8 * x + t * 2)) * Math.max(0, Math.sin((Math.PI * Y) / 550))
        glow(c, X, Y, r * 5, '#ff9132', alpha * 0.72)
        point(c, X, Y, r, '#ffe78f', alpha)
      }
    }
    c.globalAlpha = 1
  }
  function space(t) {
    a.clearRect(0, 0, W, H)
    for (let i = 0; i < Math.min(235, Math.max(82, (W * H) / 4600)); i++) {
      const [x, y, z, k, u] = particles[i],
        X = mod(x * W + 10 * sin(t * 0.45 + k * 9) + t * (z * 2 + 4), W),
        down = mode === 'christmas' || mode === 'nowruz',
        Y = mod(y * H + (down ? 1 : -1) * t * (down ? 16 + z * 34 : 5 + z * 7), H),
        alpha = 0.3 + 0.26 * sin(t * 1.45 + i * 4)
      if (mode === 'nowruz') petal(a, X, Y, 2 + 6 * z, z * 16, t * 0.7, alpha * 0.78)
      else if (mode === 'christmas') point(a, X, Y, 0.5 + z * 1.7, '#eeffff', alpha)
      else if (mode === 'ramadan') twinkle(a, X, Y, 1.2 + 3 * z, '#ffdb89', alpha)
      else {
        glow(a, X, Y, z * 11 + 1, mode === 'yalda' ? '#ff5a42' : '#be75ff', alpha * 0.3)
        point(a, X, Y, 0.3 + z * 1.4, '#ffbb81', alpha * 0.8)
      }
    }
  }
  let lastTime = 1.4
  function draw(t) {
    lastTime = t
    if (sceneVisible) scene(t)
    space(t)
  }
  Q('#season-emblem').innerHTML =
    '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round">' +
    symbols[mode] +
    '</svg>'

  let sceneVisible = true
  if (window.IntersectionObserver) {
    new IntersectionObserver(([entry]) => {
      sceneVisible = entry.isIntersecting
    }).observe(art)
  }
  fit()
  window.addEventListener('resize', () => {
    fit()
    draw(lastTime)
  })
  window.speedboxAnimate(draw, 24)
})()
