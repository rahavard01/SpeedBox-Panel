window.speedboxAnimate = (draw, rate, region) => {
    const reduced = matchMedia('(prefers-reduced-motion: reduce)')
    const lowPower = navigator.hardwareConcurrency <= 4 || navigator.connection?.saveData
    const interval = 1000 / (lowPower ? Math.min(rate, 15) : rate)
    let visible = true
    let time = 1.4
    let previous = 0
    let frame

    function tick(now) {
        const delta = now - previous
        if (delta >= interval - 1) {
            time += Math.min(delta, 120) / 1000
            previous = now
            draw(time)
        }
        frame = requestAnimationFrame(tick)
    }

    function resume() {
        cancelAnimationFrame(frame)
        if (document.hidden || reduced.matches || !visible) return
        previous = performance.now()
        frame = requestAnimationFrame(tick)
    }

    if (region && window.IntersectionObserver) {
        new IntersectionObserver(([entry]) => {
            visible = entry.isIntersecting
            resume()
        }).observe(region)
    }
    document.addEventListener('visibilitychange', resume)
    reduced.addEventListener?.('change', resume)
    draw(time)
    resume()
}
