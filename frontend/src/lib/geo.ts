/** Last known GPS fix of this device (used to stamp payments with where they were taken). */
export interface Pos { lat: number; lng: number; accuracy: number; at: number }
let last: Pos | null = null

export function remember(p: GeolocationPosition): Pos {
  last = { lat: p.coords.latitude, lng: p.coords.longitude, accuracy: p.coords.accuracy, at: Date.now() }
  return last
}

/** The last fix if it is recent enough – never waits. */
export function freshPosition(maxAgeMs = 10 * 60 * 1000): Pos | null {
  return last && Date.now() - last.at < maxAgeMs ? last : null
}

/** Ask the phone for its current position; resolves null when denied / unavailable (never throws). */
export function getPosition(timeout = 8000): Promise<Pos | null> {
  return new Promise((resolve) => {
    if (!('geolocation' in navigator)) return resolve(null)
    navigator.geolocation.getCurrentPosition((p) => resolve(remember(p)), () => resolve(null), { enableHighAccuracy: true, timeout, maximumAge: 60_000 })
  })
}
