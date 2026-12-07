import { Head, useForm } from '@inertiajs/react';
import { Button, Field, Input } from '@/Components/ui';

export default function ForcePasswordChange() {
    const form = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const submit = (e) => {
        e.preventDefault();
        form.put(route('password.update'), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
            onError: () => {
                if (form.errors.password) {
                    form.reset('password', 'password_confirmation');
                }
                if (form.errors.current_password) {
                    form.reset('current_password');
                }
            },
        });
    };

    return (
        <div className="flex min-h-screen items-center justify-center bg-slate-900/60 p-4 backdrop-blur-sm">
            <Head title="Changement de mot de passe obligatoire" />
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby="force-pwd-title"
                className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl"
            >
                <div className="mb-5">
                    <h1 id="force-pwd-title" className="text-lg font-bold text-slate-900">
                        Modification du mot de passe requise
                    </h1>
                    <p className="mt-1 text-sm text-slate-600">
                        Pour des raisons de sécurité, veuillez définir un nouveau mot de passe personnel avant d’accéder à votre espace.
                    </p>
                </div>

                <form onSubmit={submit} className="flex flex-col gap-4">
                    <Field
                        id="current_password"
                        label="Mot de passe temporaire"
                        required
                        error={form.errors.current_password}
                    >
                        <Input
                            id="current_password"
                            type="password"
                            autoComplete="current-password"
                            value={form.data.current_password}
                            onChange={(e) => form.setData('current_password', e.target.value)}
                            invalid={Boolean(form.errors.current_password)}
                            autoFocus
                        />
                    </Field>

                    <Field
                        id="password"
                        label="Nouveau mot de passe"
                        required
                        error={form.errors.password}
                    >
                        <Input
                            id="password"
                            type="password"
                            autoComplete="new-password"
                            value={form.data.password}
                            onChange={(e) => form.setData('password', e.target.value)}
                            invalid={Boolean(form.errors.password)}
                        />
                    </Field>

                    <Field
                        id="password_confirmation"
                        label="Confirmer le nouveau mot de passe"
                        required
                        error={form.errors.password_confirmation}
                    >
                        <Input
                            id="password_confirmation"
                            type="password"
                            autoComplete="new-password"
                            value={form.data.password_confirmation}
                            onChange={(e) => form.setData('password_confirmation', e.target.value)}
                            invalid={Boolean(form.errors.password_confirmation)}
                        />
                    </Field>

                    <div className="mt-2 flex justify-end">
                        <Button type="submit" variant="primary" loading={form.processing}>
                            Mettre à jour le mot de passe
                        </Button>
                    </div>
                </form>
            </div>
        </div>
    );
}
