document.querySelectorAll(".ap-dashboard-carousel").forEach((element) => {
    const button = element.querySelector(".ap-pause");
    const automatic = element.hasAttribute("data-auto-updates");
    if (!button && (!automatic || element.querySelectorAll(".carousel-item").length < 2)) return;
    const slider = new bootstrap.Carousel(element, { interval: 6500, ride: false, pause: false });
    let playing = !window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    let manuallyAdvanced = false;
    function refresh() {
        if (playing && (manuallyAdvanced || !element.matches(":hover, :focus-within"))) slider.cycle();
        else slider.pause();
        if (button) button.textContent = playing ? "Pause updates" : "Play updates";
    }
    button?.addEventListener("click", () => {
        playing = !playing;
        refresh();
        if (playing) slider.cycle();
    });
    if (automatic) {
        element.addEventListener("click", event => {
            if (event.target.closest("[data-bs-slide]")) {
                manuallyAdvanced = true;
                refresh();
            }
        });
    }
    element.addEventListener("mouseenter", refresh);
    element.addEventListener("mouseleave", refresh);
    element.addEventListener("focusin", () => {
        manuallyAdvanced = false;
        refresh();
    });
    element.addEventListener("focusout", () => setTimeout(refresh, 0));
    refresh();
});