/**
 * Phase 4 – W2-B. One high-accuracy GPS reading from the browser
 * (navigator.geolocation), as { lat, lng, accuracy } in metres.
 *
 * Rejects with an Error whose `i18nKey` names a translated message:
 * permission refused, position unavailable, timeout, or no geolocation
 * support (also when the page is not served over https).
 */
export function readPosition({ timeout = 20000 } = {}) {
    return new Promise((resolve, reject) => {
        const fail = (key) => {
            const err = new Error(key);
            err.i18nKey = key;
            reject(err);
        };
        if (!globalThis.navigator?.geolocation || globalThis.isSecureContext === false) {
            fail('GPS_Not_Supported');
            return;
        }
        navigator.geolocation.getCurrentPosition(
            (pos) => resolve({
                lat: Number(pos.coords.latitude.toFixed(7)),
                lng: Number(pos.coords.longitude.toFixed(7)),
                accuracy: Math.round(pos.coords.accuracy || 0),
            }),
            (error) => {
                if (error.code === 1) fail('GPS_Permission_Denied');
                else if (error.code === 3) fail('GPS_Timeout');
                else fail('GPS_Unavailable');
            },
            { enableHighAccuracy: true, timeout, maximumAge: 0 },
        );
    });
}

/** Google Maps link for a stored point (opens in a new tab). */
export function mapLink(lat, lng) {
    if (lat === null || lat === undefined || lng === null || lng === undefined) return null;
    return `https://www.google.com/maps?q=${lat},${lng}`;
}
