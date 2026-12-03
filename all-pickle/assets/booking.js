const options = document.querySelector("#booking-options");
const booking = document.querySelector("#booking-confirm");
if (options) {
    options.elements.bookingDate.addEventListener("change", () => {
        if (booking) {
            booking.querySelector("button").disabled = true;
            booking.elements.endTime.disabled = true;
            options.elements.startTime.value = "";
        }
        if (options.reportValidity()) options.requestSubmit();
    });
}
if (booking) {
    const slots = JSON.parse(booking.dataset.slots);
    const start = options.elements.startTime;
    const end = booking.elements.endTime;
    const total = document.querySelector("#booking-total");
    const pesos = new Intl.NumberFormat("en-PH", {style: "currency", currency: "PHP"});
    function updateTotal() {
        const hours = parseInt(end.value, 10) - parseInt(start.value, 10);
        total.textContent = hours > 0
            ? hours + (hours === 1 ? " hour" : " hours") + " · " + pesos.format(hours * Number(total.dataset.rate)) + " total"
            : "";
        booking.querySelector("button").disabled = !end.value;
    }
    function updateEnds() {
        const previous = end.value;
        booking.elements.startTime.value = start.value;
        end.replaceChildren(new Option("Choose an end time", ""));
        for (let time = start.value; slots[time]; time = slots[time]) {
            end.add(new Option(slots[time], slots[time]));
        }
        end.value = previous;
        if (end.selectedIndex < 0) end.selectedIndex = 0;
        end.disabled = !start.value;
        updateTotal();
    }
    start.addEventListener("change", updateEnds);
    end.addEventListener("change", updateTotal);
    updateEnds();
}
