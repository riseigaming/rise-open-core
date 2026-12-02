const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

document.querySelectorAll('[data-emerald-carousel]').forEach((carousel) => {
    const track = carousel.querySelector('[data-emerald-track]');
    const controls = carousel.querySelector('[data-emerald-controls]');
    const [previous, next] = controls.querySelectorAll('button');

    const update = () => {
        const remaining = track.scrollWidth - track.clientWidth;
        controls.hidden = remaining <= 1;
        previous.disabled = track.scrollLeft <= 1;
        next.disabled = track.scrollLeft >= remaining - 1;
    };

    [previous, next].forEach((button) => {
        button.addEventListener('click', () => {
            const step = (track.children[1]?.offsetLeft ?? track.clientWidth) - track.firstElementChild.offsetLeft;
            track.scrollBy({
                left: Number(button.dataset.emeraldDirection) * step,
                behavior: reducedMotion.matches ? 'instant' : 'smooth',
            });
        });
    });

    track.addEventListener('scroll', update, { passive: true });
    new ResizeObserver(update).observe(track);
    update();
});

const providers = document.querySelector('.emeraldSearch select');
providers?.addEventListener('change', () => providers.form.requestSubmit());
