/**
 * Zugriff auf die eigene API (PHP + MySQL, liegt unter /api neben der App).
 * Die Anmeldung läuft über ein HttpOnly-Cookie, das der Server setzt.
 */

export interface AppUser {
  id: number;
  email: string;
  full_name: string | null;
}

const API_BASE = `${import.meta.env.BASE_URL}api`;

export class ApiError extends Error {
  status: number;

  constructor(message: string, status: number) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
  }
}

export async function apiRequest<T>(path: string, body?: unknown, method?: 'GET' | 'POST'): Promise<T> {
  const usePost = method ? method === 'POST' : body !== undefined;

  let response: Response;
  try {
    response = await fetch(`${API_BASE}/${path}`, {
      method: usePost ? 'POST' : 'GET',
      credentials: 'same-origin',
      headers: usePost
        ? { 'Content-Type': 'application/json', 'X-Requested-With': 'lastprofil' }
        : undefined,
      body: usePost ? JSON.stringify(body ?? {}) : undefined,
    });
  } catch {
    throw new ApiError('Server nicht erreichbar', 0);
  }

  let data: any = null;
  try {
    data = await response.json();
  } catch {
    // Antwort ohne JSON (z. B. Fehlerseite des Webservers)
  }

  if (!response.ok) {
    throw new ApiError(data?.error || `Serverfehler (${response.status})`, response.status);
  }

  return data as T;
}

export const signIn = async (email: string, password: string) => {
  try {
    const data = await apiRequest<{ user: AppUser }>('auth.php?action=login', { email, password });
    return { data, error: null };
  } catch (error) {
    return { data: null, error: error as Error };
  }
};

export const signOut = async () => {
  try {
    await apiRequest('auth.php?action=logout', {});
    return { error: null };
  } catch (error) {
    return { error: error as Error };
  }
};

export const getCurrentUser = async () => {
  try {
    const { user } = await apiRequest<{ user: AppUser | null }>('auth.php?action=me');
    return { user, error: null };
  } catch (error) {
    return { user: null, error: error as Error };
  }
};

/** E-Mail-Adresse, für die ein Einladungslink gilt. */
export const getInvite = (token: string) =>
  apiRequest<{ email: string }>(`auth.php?action=invite&token=${encodeURIComponent(token)}`);

/** Setzt das Passwort über einen Einladungslink und meldet den Benutzer an. */
export const setPasswordWithInvite = (token: string, password: string) =>
  apiRequest<{ user: AppUser }>('auth.php?action=set-password', { token, password });
