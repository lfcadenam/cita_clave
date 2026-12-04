import { HttpInterceptorFn, HttpErrorResponse } from '@angular/common/http';
import { inject } from '@angular/core';
import { Router } from '@angular/router';
import { catchError, throwError } from 'rxjs';
import { AuthService } from '../services/auth.service';
import { PublicTenantContextService } from '../services/public-tenant-context.service';

/**
 * Interceptor funcional que inyecta automáticamente el token Bearer Sanctum
 * y el slug del tenant activo tanto en rutas administrativas como en el portal público (/s/:slug).
 */
export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const authService = inject(AuthService);
  const publicTenantContext = inject(PublicTenantContextService);
  const router = inject(Router);

  let headersConfig: Record<string, string> = {
    'Accept': 'application/json',
  };

  const isAdminOrAuthRequest =
    req.url.includes('/admin/') ||
    req.url.includes('/super-admin/') ||
    req.url.includes('/auth/');

  const token = authService.token();
  if (token) {
    headersConfig['Authorization'] = `Bearer ${token}`;
  }

  if (isAdminOrAuthRequest) {
    const tenant = authService.currentTenant();
    if (tenant && tenant.slug) {
      headersConfig['X-Tenant-Slug'] = tenant.slug;
    }
  } else {
    const publicSlug = publicTenantContext.getActiveSlug();
    if (publicSlug) {
      headersConfig['X-Tenant-Slug'] = publicSlug;
    }
  }

  let modifiedReq = req;
  if (Object.keys(headersConfig).length > 0) {
    modifiedReq = req.clone({
      setHeaders: headersConfig
    });
  }

  return next(modifiedReq).pipe(
    catchError((error: HttpErrorResponse) => {
      // Si el servidor responde 401 (No autorizado) en una ruta de admin, reiniciar sesión
      if (error.status === 401 && !req.url.includes('/auth/login')) {
        authService.clearSession();
        router.navigate(['/admin/login']);
      }
      return throwError(() => error);
    })
  );
};
