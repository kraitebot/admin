// Page change fade: the content column fades out, the page is swapped, and the
// new content fades in. The shell around it stays. Back and forward skip the
// fade out, because cancelling those would desync the address bar.
//
// A failed page request fires no event at all, so a time limit brings the
// content back and lets the caller correct whatever already moved.
export const installPageFade = ({
    doc,
    navigate,
    onStranded = () => {},
    fadeMs = 160,
    recoverMs = 5000,
    later = (callback, ms) => setTimeout(callback, ms),
    cancel = (handle) => clearTimeout(handle),
    nextFrame = (callback) => requestAnimationFrame(callback),
}) => {
    let swapTimer = null;
    let recoveryTimer = null;
    let releasing = false;

    const content = () => doc.querySelector('.content');

    const reveal = () => {
        const element = content();
        if (!element) {
            return;
        }

        element.style.transition = '';
        element.style.opacity = '';
    };

    doc.addEventListener('livewire:navigate', (event) => {
        if (releasing) {
            return; // our own delayed request: swap now
        }

        // A newer choice replaces one still waiting for its fade.
        cancel(swapTimer);

        const element = content();
        if (event.detail.history || !element) {
            return;
        }

        event.preventDefault();
        element.style.opacity = '0';
        swapTimer = later(() => {
            releasing = true;
            try {
                navigate(event.detail.url.href);
            } finally {
                releasing = false;
            }
        }, fadeMs);

        cancel(recoveryTimer);
        recoveryTimer = later(() => {
            reveal();
            onStranded();
        }, recoverMs);
    });

    doc.addEventListener('livewire:navigating', (event) => {
        cancel(recoveryTimer);

        // Snap the incoming content to transparent inside the swap, before
        // the browser paints it, so only the content column fades.
        event.detail.onSwap(() => {
            const element = content();
            if (!element) {
                return;
            }

            element.style.transition = 'none';
            element.style.opacity = '0';
        });
    });

    doc.addEventListener('livewire:navigated', () => {
        cancel(recoveryTimer);

        // Release on the frame after next, so the CSS transition runs.
        nextFrame(() => nextFrame(reveal));
    });
};
