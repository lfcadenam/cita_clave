import { Injectable, signal } from '@angular/core';

/**
 * Servicio liviano que conserva el slug del salón público cuando el usuario
 * accede mediante la ruta instantánea `/s/:slug` o query params `?tenant=` / `?slug=`.
 */
@Injectable({
  providedIn: 'root'
})
export class PublicTenantContextService {
  private readonly slugSignal = signal<string | null>(null);

  setSlug(slug: string | null | undefined): void {
    const clean = (slug || '').trim().toLowerCase();
    this.slugSignal.set(clean || null);
  }

  clearSlug(): void {
    this.slugSignal.set(null);
  }

  /**
   * Retorna el slug público activo desde la señal o extrayéndolo de `window.location`
   * como respaldo inmediato antes de la resolución del enrutador.
   */
  getActiveSlug(): string | null {
    const current = this.slugSignal();
    if (current) {
      return current;
    }

    if (typeof window === 'undefined') {
      return null;
    }

    const pathMatch = window.location.pathname.match(/^\/s\/([a-zA-Z0-9_-]+)/);
    if (pathMatch && pathMatch[1]) {
      return pathMatch[1].toLowerCase();
    }

    const params = new URLSearchParams(window.location.search);
    const querySlug = params.get('tenant') || params.get('slug');
    if (querySlug && querySlug.trim()) {
      return querySlug.trim().toLowerCase();
    }

    return null;
  }
}
