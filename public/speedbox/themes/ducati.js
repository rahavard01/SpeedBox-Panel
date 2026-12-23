(() => {
  const motion = {};
  const smoke = async () => {
    const hero = document.querySelector(".arcade"), photo = hero.querySelector(".photo");
    if (photo.decode) await photo.decode();
    const f = Math.PI / 2;
    motion.slip = (t) => 0.49 - 0.33 * Math.cos(f * t) - 0.18 * Math.cos(2 * f * t + 0.7);
    motion.spin = (t, rear) => t * (rear ? 3.125 : 3) - 0.5 * Math.sin(f * t) / f - 0.14 * Math.sin(2 * f * t + 0.7) / (2 * f);
    const c = document.createElement("canvas");
    c.width = 224;
    c.height = 134;
    c.style.cssText = "position:absolute;pointer-events:none;z-index:-2;";
    hero.insertBefore(c, photo.nextSibling);
    function fit() {
      const w = photo.clientWidth;
      const h = w * photo.naturalHeight / photo.naturalWidth;
      c.style.width = 470 * w / 1672 + "px";
      c.style.height = 345 * h / 941 + "px";
      c.style.left = photo.offsetLeft + photo.clientWidth / 2 + (1202 / 1672 - 0.5) * w + "px";
      c.style.top = hero.clientHeight / 2 + (90 / 941 - 0.5) * h + "px";
    }
    fit();
    if (window.ResizeObserver) {
      const observer = new ResizeObserver(fit);
      observer.observe(photo);
      observer.observe(hero);
    } else window.addEventListener("resize", fit);
    const cx = c.getContext("2d"), frame = cx.createImageData(c.width, c.height), buf = frame.data;
    const noise = new Float32Array(65536);
    let seed = 87;
    for (let j = 0; j < noise.length; j++) noise[j] = (seed = Math.imul(seed, 1664525) + 1013904223 >>> 0) / 4294967296;
    function N(x, y) {
      const i = Math.floor(x), j = Math.floor(y);
      let u = x - i, v = y - j;
      u *= u * (3 - 2 * u);
      v *= v * (3 - 2 * v);
      const k = i & 255, m = i + 1 & 255, f2 = (j & 255) << 8, h = (j + 1 & 255) << 8;
      return (noise[f2 + k] * (1 - u) + noise[f2 + m] * u) * (1 - v) + (noise[h + k] * (1 - u) + noise[h + m] * u) * v;
    }
    function F(x, y) {
      return 0.5 * N(x, y) + 0.26 * N(y * 2.12 + 18, -x * 2.12) + 0.138 * N(x * 4.33, y * 4.33) + 0.07 * N(x * 8.92, y * 8.92) + 0.032 * N(y * 17.9, -x * 17.9);
    }
    const clip = (x) => Math.max(0, Math.min(1, x));
    function smooth(x) {
      x = clip(x);
      return x * x * (3 - 2 * x);
    }
    function flow(t) {
      const wind = t * 4.75 - 0.4 * Math.sin(f * t);
      for (let i = 0; i < c.width; i++) {
        const x = 1202 + i * 470 / c.width;
        const d = (x - 1226) / 446;
        if (d <= 0) continue;
        const k1 = motion.slip(t - d * 0.46);
        const r1 = 317 - 64 * d - 26 * (1 - Math.exp(-5 * d));
        const r2 = 361 - 38 * d - 23 * (1 - Math.exp(-4 * d));
        const width = 11 + 73 * d * (1 + 0.36 * k1);
        const power = (0.58 + 0.38 * k1 + 0.1 * Math.sin(t * 12 - 6 * d)) * smooth(d * 30) * (1 - 0.37 * d);
        for (let j = 0; j < c.height; j++) {
          const k = (i + j * c.width) * 4, y = 90 + j * 345 / c.height;
          buf[k + 3] = 0;
          if (y < r1 - 2 * width || y > r2 + 2 * width) continue;
          let u = d * 4.9 - wind, v = y / 66 + t * 0.55;
          const qx = F(u + 37.6, v - t * 0.25) - 0.5, qy = F(u * 0.87, v + 27.9) - 0.5;
          const wx = u + 2.2 * qx, wy = v + 2.5 * qy;
          const cloud = F(wx, wy), lobe = F(u * 1.92 - 1.65 * qy, v * 1.82 + 1.57 * qx - t * 0.68);
          const span1 = (y - r1) / width + 1.3 * qy + 0.36 * qx;
          const span2 = (y - r2) / width + 1.46 * qy - 0.58 * qx;
          const wisps = cloud * 0.62 + lobe * 0.38;
          const a = clip((wisps - 0.15) * 2.1 - 0.48 * span1 * span1);
          const b = clip((wisps - 0.14) * 2 - 0.48 * span2 * span2) * smooth((d - 0.012) * 18);
          const core = (Math.exp(-span1 * span1 * 2.5) + Math.exp(-span2 * span2 * 2.8) * smooth((d - 0.01) * 35)) * smooth(d * 58) * Math.exp(-4 * d) * (0.41 + 0.12 * Math.sin(t * 13 - 16 * d));
          const fog = ((a + b - a * b) * power + core) * smooth((y - 90) / 57) * smooth((435 - y) / 53);
          const tint = Math.exp(-Math.abs(0.14 - d) * 3.65);
          const light = 55 * cloud + 48 * lobe - 43;
          buf[k] = 169 + 81 * tint + light;
          buf[k + 1] = 192 - 45 * tint + light;
          buf[k + 2] = 219 - 46 * tint + light;
          buf[k + 3] = Math.min(0.86, fog) * 255;
        }
      }
      cx.putImageData(frame, 0, 0);
    }
    motion.flow = (t) => {
      if (t < 7) {
        flow(t);
        return;
      }
      flow(t);
      const copy = buf.slice();
      flow(t - 8);
      const a = smooth(t - 7);
      for (let i = 0; i < buf.length; i++) buf[i] = a * buf[i] + (1 - a) * copy[i];
      cx.putImageData(frame, 0, 0);
    };
    flow(0);
  };
  const wheels = () => {
    const photo = document.querySelector(".arcade .photo"), hero = photo.parentElement;
    const canvas = document.createElement("canvas"), ctx = canvas.getContext("2d");
    canvas.width = 1672;
    canvas.height = 941;
    canvas.style.cssText = "position:absolute;pointer-events:none;z-index:-2";
    hero.insertBefore(canvas, photo.nextSibling);
    function fit() {
      const w = photo.clientWidth, h = w * 941 / 1672;
      canvas.style.width = w + "px";
      canvas.style.height = h + "px";
      canvas.style.left = photo.offsetLeft + photo.clientWidth / 2 - w / 2 + "px";
      canvas.style.top = hero.clientHeight / 2 + -h * 0.5 + "px";
    }
    fit();
    if (window.ResizeObserver) {
      const observer = new ResizeObserver(fit);
      observer.observe(photo);
      observer.observe(hero);
    } else window.addEventListener("resize", fit);
    const tau = Math.PI * 2, cos = Math.cos, sin = Math.sin, clamp = (x) => Math.min(1, Math.max(0, x));
    const disk = (x, y, r, color) => {
      ctx.beginPath();
      ctx.arc(x, y, r, 0, tau);
      ctx.fillStyle = color;
      ctx.fill();
    };
    function ring(x, y, r, width, color, start = 0, end = tau) {
      ctx.lineWidth = width;
      ctx.strokeStyle = color;
      ctx.beginPath();
      ctx.arc(x, y, r, start, end);
      ctx.stroke();
    }
    function fill(points, color) {
      ctx.beginPath();
      points.forEach(([x, y], i) => i ? ctx.lineTo(x, y) : ctx.moveTo(x, y));
      ctx.closePath();
      ctx.fillStyle = color;
      ctx.fill();
    }
    function grad(x, y, u, v, colors) {
      const g = ctx.createLinearGradient(x, y, u, v);
      colors.forEach((c, i) => g.addColorStop(i / (colors.length - 1), c));
      return g;
    }
    const wheels2 = [{ x: 323, y: 653, rx: 138, ry: 140, hub: 8, rear: false }, { x: 1197, y: 617, rx: 119, ry: 129, hub: 17, rear: true }];
    function paintWheel(w, t) {
      let { x, y, rx, ry, hub, rear } = w;
      const a = -tau * motion.spin(t, rear);
      ctx.save();
      ctx.translate(x, y);
      ctx.transform(rx / 130, 0, -0.016, ry / 130, 0, 0);
      const plate = grad(-118, -86, -76, 125, rear ? ["#475665", "#788898", "#30415a", "#694152", "#374253"] : ["#2d3241", "#ae3e55", "#423743", "#8492a3", "#3a4555"]);
      disk(0, 0, 128, plate);
      ring(0, 0, 120, 18, grad(-90, -35, 82, 95, ["#07080c", "#171d24", "#151519", "#506076", "#080b12"]));
      ring(0, 0, 126, 3, "#286898");
      ring(0, 0, 124, 6, "#11151d");
      ring(0, 0, 129, 3.2, "#ad101b");
      const point = (q, r, s = 0) => [hub * (1 - r / 130) + r * cos(q) + s, r * sin(q)];
      for (let i = 0; i < 5; i++) {
        const v = a + i * tau / 5;
        for (let sign of [-1, 1]) {
          let curve = (q) => [point(q + sign * 0.09, 24), point(q + sign * 0.085, 72), point(q + sign * 0.23, 119), point(q + sign * 0.14, 119), point(q - sign * 0.05, 65), point(q - sign * 0.17, 28)];
          let trail = curve(v);
          const lit = Math.pow(0.5 + 0.5 * Math.cos(2 * v - 0.9), 3);
          fill(trail.map(([x2, y2]) => [x2 - 6, y2]), "#07090c");
          fill(trail, grad(...point(v, 26), ...point(v, 120), ["#363d48", "#11151a", lit > 0.38 ? "#4d5360" : "#20232d", "#0c1116"]));
          fill([trail[1], trail[2], point(v + sign * 0.21, 119), point(v + sign * 0.047, 70)], lit > 0.4 ? "#b6cad5" : "#718097");
        }
      }
      if (!rear) {
        ring(3, 0, 84, 24, grad(-47, -99, 62, 91, ["#58575d", "#b7bec8", "#646b75", "#abb1b8", "#636970"]));
        ring(3, 0, 93, 1.8, "#d4d7db");
        ring(3, 0, 75, 2, "#646c77");
        for (let i = 0; i < 42; i++) {
          let q = a + i * tau / 42;
          disk(3 + cos(q) * 88, sin(q) * 88, 2.2, "#25262c");
          disk(3 + cos(q + 0.04) * 80, sin(q + 0.04) * 80, 1.75, "#303237");
        }
        for (let i = 0; i < 9; i++) {
          let q = a + i * tau / 9;
          fill([point(q - 0.22, 27), point(q - 0.082, 74), point(q + 0.088, 74), point(q + 0.18, 28)], "#23262c");
          disk(...point(q, 69), 4, "#a1a6ae");
          disk(...point(q, 69), 2, "#424753");
        }
      }
      ring(0, 0, 129, 4, "#ff2e33", a + 0.2, a + 1.68);
      ring(0, 0, 128, 4, "#ffe5db", a, a + 0.19);
      ring(0, 0, 128, 4, "#ff464a", a + 2.25, a + 3.6);
      ring(0, 0, 125, 2.2, "#c7e4ff", a + 2.35, a + 2.62);
      ctx.restore();
    }
    function mask() {
      ctx.save();
      ctx.globalCompositeOperation = "destination-out";
      for (let pts of [
        [[286, 471], [293, 614], [316, 643], [338, 652], [389, 544], [415, 476]],
        [[338, 623], [409, 577], [427, 576], [447, 626], [449, 660], [414, 674], [373, 659], [332, 670]],
        [[1003, 523], [1222, 535], [1170, 552], [1197, 579], [1182, 670], [1198, 680], [1181, 700], [1134, 702], [1120, 671], [1020, 649]]
      ]) fill(pts, "#000");
      disk(327, 650, 37, "#000");
      disk(1213, 614, 64, "#000");
      ctx.restore();
    }
    function glow(x, y, w, h, level, rgb) {
      ctx.save();
      ctx.translate(x, y);
      ctx.scale(w, h);
      let f = ctx.createRadialGradient(0, 0, 0, 0, 0, 1);
      f.addColorStop(0, "rgba(" + rgb + "," + level + ")");
      f.addColorStop(0.38, "rgba(" + rgb + "," + level * 0.47 + ")");
      f.addColorStop(1, "rgba(" + rgb + ",0)");
      ctx.fillStyle = f;
      ctx.fillRect(-1, -1, 2, 2);
      ctx.restore();
    }
    function lighting(t) {
      ctx.globalCompositeOperation = "lighter";
      const power = motion.slip(t);
      glow(1183, 274, 115, 52, 0.29 + 0.24 * power, "255,13,19");
      glow(309, 373, 97, 41, 0.2 + 0.1 * sin(t * tau * 0.75), "98,189,255");
      for (let i = 0; i < 21; i++) {
        const position = t * (1 + i % 3) / 2 + i * 0.382;
        const x = position % 1 * 2010 - 160, y = 861 + sin(92 * i) * 38 + 37 * (x / 2010);
        const alpha = clamp((x + 30) / 220) * clamp((1810 - x) / 230);
        glow(x, y, 60 + i % 4 * 44, 1.5 + i % 4, 0.15 * alpha, i % 3 ? "128,196,243" : "255,28,43");
      }
      for (let i = 0; i < 62; i++) {
        let progress = (i * 0.61803 + (11 + i % 11) * t / 8) % 1, rear = i > 23;
        let x = (rear ? 1210 : 345) + progress * (200 + sin(113 * i) * 115);
        let y = (rear ? 804 : 844) + 8 * cos(i * 44) - (8 + 23 * (1 + sin(i * 30))) * 4 * progress * (1 - progress);
        ctx.globalAlpha = 0.6 * sin(progress * Math.PI) * (0.6 + 0.4 * power);
        ctx.beginPath();
        ctx.moveTo(x, y);
        ctx.lineTo(x + 6 + i % 6, y + 3 * (progress - 0.5));
        ctx.lineWidth = i % 3 === 0 ? 2 : 1.15;
        ctx.strokeStyle = i % 4 ? "#b4e0ff" : "#ff939f";
        ctx.stroke();
      }
      ctx.globalAlpha = 1;
      ctx.globalCompositeOperation = "source-over";
    }
    motion.drive = (t) => {
      ctx.clearRect(0, 0, 1672, 941);
      for (let w of wheels2) for (let j = 0; j < 5; j++) {
        ctx.globalAlpha = j === 0 ? 1 : 0.11;
        paintWheel(w, t + (j - 1) * 172e-5);
      }
      ctx.globalAlpha = 1;
      mask();
      lighting(t);
    };
    motion.drive(0);
  };
  if (!matchMedia("(prefers-reduced-motion: reduce)").matches) smoke().then(() => {
    wheels();
    let last = -1;
    window.speedboxAnimate((t) => {
      motion.drive(t % 8);
      if (t - last >= 0.074) {
        last = t;
        motion.flow(t % 8);
      }
    }, 30, document.querySelector(".arcade"));
  }).catch(error => {console.warn(error);
  });
})();
