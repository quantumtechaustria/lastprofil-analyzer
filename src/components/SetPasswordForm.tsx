import React, { useEffect, useState } from 'react';
import { Zap } from 'lucide-react';
import { getInvite, setPasswordWithInvite } from '../lib/backend';

interface SetPasswordFormProps {
  /** Token aus dem Einladungslink */
  token: string;
  /** Passwort gesetzt und angemeldet */
  onSuccess: () => void;
  /** Zur normalen Anmeldung wechseln */
  onCancel: () => void;
}

const MIN_PASSWORD_LENGTH = 10;

/** Formular hinter dem Einladungslink: Der Benutzer legt sein Passwort selbst fest. */
export default function SetPasswordForm({ token, onSuccess, onCancel }: SetPasswordFormProps) {
  const [email, setEmail] = useState<string | null>(null);
  const [password, setPassword] = useState('');
  const [repeat, setRepeat] = useState('');
  const [checking, setChecking] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [linkInvalid, setLinkInvalid] = useState(false);

  useEffect(() => {
    let cancelled = false;
    getInvite(token)
      .then(invite => {
        if (!cancelled) setEmail(invite.email);
      })
      .catch((err: Error) => {
        if (cancelled) return;
        setLinkInvalid(true);
        setError(err.message || 'Der Link ist ungültig oder abgelaufen');
      })
      .finally(() => {
        if (!cancelled) setChecking(false);
      });
    return () => {
      cancelled = true;
    };
  }, [token]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');

    if (password.length < MIN_PASSWORD_LENGTH) {
      setError(`Das Passwort muss mindestens ${MIN_PASSWORD_LENGTH} Zeichen lang sein`);
      return;
    }
    if (password !== repeat) {
      setError('Die beiden Passwörter stimmen nicht überein');
      return;
    }

    setSaving(true);
    try {
      await setPasswordWithInvite(token, password);
      onSuccess();
    } catch (err: any) {
      setError(err.message || 'Passwort konnte nicht gespeichert werden');
    } finally {
      setSaving(false);
    }
  };

  const inputClass =
    'mt-1 block w-full rounded-md border-0 py-1.5 px-3 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 placeholder:text-gray-400 focus:ring-2 focus:ring-inset focus:ring-sky-600 sm:text-sm sm:leading-6';

  return (
    <div className="rounded-lg bg-white px-4 pb-4 pt-5 text-left shadow-xl sm:mx-auto sm:w-full sm:max-w-sm sm:p-6">
      <div className="text-center">
        <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-sky-100">
          <Zap className="h-6 w-6 text-sky-600" />
        </div>
        <h3 className="mt-3 text-base font-semibold leading-6 text-gray-900">Passwort festlegen</h3>
        {email && (
          <p className="mt-2 text-sm text-gray-500">
            Konto: <span className="font-medium text-gray-700">{email}</span>
          </p>
        )}
      </div>

      {checking ? (
        <p className="mt-6 text-center text-sm text-gray-500">Link wird geprüft...</p>
      ) : linkInvalid ? (
        <div className="mt-6 space-y-4">
          <div className="rounded-md bg-red-50 p-3 text-sm text-red-700">{error}</div>
          <button
            type="button"
            onClick={onCancel}
            className="flex w-full justify-center rounded-md bg-sky-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-sky-500"
          >
            Zur Anmeldung
          </button>
        </div>
      ) : (
        <form onSubmit={handleSubmit} className="mt-6 space-y-4">
          {error && <div className="rounded-md bg-red-50 p-3 text-sm text-red-700">{error}</div>}

          <div>
            <label htmlFor="new-password" className="block text-sm font-medium leading-6 text-gray-900">
              Neues Passwort
            </label>
            <input
              id="new-password"
              type="password"
              required
              autoComplete="new-password"
              value={password}
              onChange={e => setPassword(e.target.value)}
              className={inputClass}
            />
            <p className="mt-1 text-xs text-gray-500">Mindestens {MIN_PASSWORD_LENGTH} Zeichen</p>
          </div>

          <div>
            <label htmlFor="repeat-password" className="block text-sm font-medium leading-6 text-gray-900">
              Passwort wiederholen
            </label>
            <input
              id="repeat-password"
              type="password"
              required
              autoComplete="new-password"
              value={repeat}
              onChange={e => setRepeat(e.target.value)}
              className={inputClass}
            />
          </div>

          <button
            type="submit"
            disabled={saving}
            className="flex w-full justify-center rounded-md bg-sky-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-sky-500 disabled:opacity-50"
          >
            {saving ? 'Speichern...' : 'Passwort speichern und anmelden'}
          </button>
        </form>
      )}
    </div>
  );
}
