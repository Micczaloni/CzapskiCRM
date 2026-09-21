import { lazy, Suspense } from 'react';

const AuthHeroSceneLazy = lazy(() =>
  import('./AuthHeroScene').then((m) => ({ default: m.AuthHeroScene }))
);

/** Lazy Three.js hero — keeps main bundle smaller. */
export function AuthHero() {
  return (
    <Suspense fallback={<div className="auth-hero-scene" aria-hidden="true" />}>
      <AuthHeroSceneLazy />
    </Suspense>
  );
}
