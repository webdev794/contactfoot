import { router } from '@inertiajs/react';
import { RefObject, useEffect } from 'react';

/**
 * Keeps an element (a message shown after a redirect) in view while `active`: scrolls to it at once, and again on
 * Inertia's next "navigate" (B314: on a first page load, e.g. a new tab, Inertia puts the scroll back to the top just
 * after the page is set up, then sends "navigate"). Whichever comes last wins, so the element stays in view.
 */
export function useScrollIntoView(ref: RefObject<HTMLElement | null>, active: boolean) {
    useEffect(() => {
        if (!active) return;
        const show = () => ref.current?.scrollIntoView({ block: 'center' });
        show();
        const off = router.on('navigate', () => {
            off();
            show();
        });
        return off;
    }, [ref, active]);
}
