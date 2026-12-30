import axios from "axios";
import { onMounted, onUnmounted, ref, watch, type Ref } from "vue";

export interface IdleSession {
    remainingMs: number;
    warningMs: number;
}

const events = ["pointerdown", "pointermove", "keydown", "scroll", "input"] as const;
const activityUrl = "/session/activity";

export function useIdleSession(session: Readonly<Ref<IdleSession | null | undefined>>) {
    const seconds = ref<number | null>(null);
    const renewing = ref(false);
    let expiresAt = 0;
    let warningMs = 0;
    let lastPostAt = 0;
    let latestActivityAt = 0;
    let timer: number | undefined;
    let queuedPost: number | undefined;
    let inFlight = false;

    function sync(data: IdleSession) {
        expiresAt = Date.now() + data.remainingMs;
        warningMs = data.warningMs;
        tick();
    }

    async function check(renew: boolean) {
        if (inFlight) return;
        inFlight = true;
        if (renew) {
            renewing.value = true;
            lastPostAt = Date.now();
        }

        try {
            const { data } = await axios.request<IdleSession>({
                method: renew ? "POST" : "GET",
                url: activityUrl,
                headers: { Accept: "application/json" },
                timeout: 5000,
            });
            sync(data);
        } catch (error) {
            const status = axios.isAxiosError(error) ? error.response?.status : undefined;
            if (status === 401 || status === 419 || seconds.value === 0) {
                window.location.replace("/login");
            }
        } finally {
            inFlight = false;
            renewing.value = false;
        }
    }

    function tick() {
        if (!expiresAt) return;
        const remaining = Math.max(0, expiresAt - Date.now());
        seconds.value = remaining <= warningMs ? Math.ceil(remaining / 1000) : null;

        // Consultar al servidor al vencer permite respetar actividad en otra pestaña.
        if (remaining === 0) void check(false);
    }

    function scheduleRenewal() {
        window.clearTimeout(queuedPost);
        if (seconds.value !== null || document.hidden) return;

        const now = Date.now();
        const delay = Math.max(0, Math.min(
            latestActivityAt + 1000 - now,
            lastPostAt + 30_000 - now,
        ));
        queuedPost = window.setTimeout(() => {
            if (inFlight) {
                queuedPost = window.setTimeout(scheduleRenewal, 1000);
            } else if (seconds.value === null && !document.hidden && latestActivityAt > lastPostAt) {
                void check(true);
            }
        }, delay);
    }

    function onActivity(event: Event) {
        if (!event.isTrusted || !expiresAt || seconds.value !== null || document.hidden) return;
        latestActivityAt = Date.now();
        scheduleRenewal();
    }

    function onVisibility() {
        if (!document.hidden && expiresAt) {
            tick();
            void check(false);
        }
    }

    watch(session, (data) => {
        if (data && !expiresAt) sync(data);
    }, { immediate: true });

    onMounted(() => {
        for (const event of events) window.addEventListener(event, onActivity, { passive: true, capture: true });
        document.addEventListener("visibilitychange", onVisibility);
        timer = window.setInterval(tick, 150);
    });

    onUnmounted(() => {
        for (const event of events) window.removeEventListener(event, onActivity, true);
        document.removeEventListener("visibilitychange", onVisibility);
        window.clearInterval(timer);
        window.clearTimeout(queuedPost);
    });

    return { seconds, renewing, staySignedIn: () => check(true) };
}
