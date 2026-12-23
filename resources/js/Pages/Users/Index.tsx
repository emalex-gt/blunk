import InputError from '@/Components/InputError';
import Modal from '@/Components/Modal';
import TextInput from '@/Components/TextInput';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { DialogTitle } from '@headlessui/react';
import { Head, router, useForm } from '@inertiajs/react';
import { FormEvent, ReactNode, useRef, useState } from 'react';

type User = {
    id: number;
    name: string;
    email: string;
    role: string;
    is_active: boolean;
    current_branch_id: number | null;
    current_branch: Branch | null;
    all_branches_access: boolean;
    branch_accesses: { branch_id: number }[];
};

type Branch = {
    id: number;
    name: string;
    code: string | null;
};

type Limits = {
    active_users: number;
    max_users: number;
};

const roleLabels: Record<string, string> = {
    owner: 'Propietario',
    admin: 'Administrador',
    cashier: 'Cajero',
    stock_manager: 'Inventario',
};
const emptyPassword = { password: '', password_confirmation: '' };

export default function Index({
    users,
    limits,
    roles,
    role_options = [],
    branches_enabled = false,
    branches = [],
    password_reset_user_ids = [],
    password_max_bytes = null,
}: {
    users: User[];
    limits: Limits;
    roles: string[];
    role_options?: { key: string; name: string }[];
    branches_enabled?: boolean;
    branches?: Branch[];
    password_reset_user_ids?: number[];
    password_max_bytes?: number | null;
}) {
    const [editing, setEditing] = useState<User | null>(null);
    const [resetTarget, setResetTarget] = useState<User | null>(null);
    const [passwordVisible, setPasswordVisible] = useState(false);
    const [passwordNotice, setPasswordNotice] = useState('');
    const passwordSubmission = useRef(false);
    const reachedLimit = limits.active_users >= limits.max_users;
    const nearLimit = !reachedLimit && limits.max_users > 1 && limits.active_users >= limits.max_users - 1;
    const hasSingleBranch = branches.length === 1;
    const usesSimpleBranchSelector = branches.length > 1 && !branches_enabled;
    const usesBranchAccessControls = branches.length > 1 && branches_enabled;
    const form = useForm({
        name: '',
        email: '',
        role: 'cashier',
        is_active: true,
        password: '',
        password_confirmation: '',
        current_branch_id: '',
        branch_access_mode: 'all' as 'all' | 'selected',
        branch_ids: [] as number[],
    });
    const activeBranchOptions = form.data.branch_access_mode === 'selected'
        ? form.data.branch_ids
            .map((branchId) => branches.find((branch) => branch.id === branchId))
            .filter((branch): branch is Branch => Boolean(branch))
        : branches;

    const passwordForm = useForm(emptyPassword);

    function startCreate() {
        setEditing(null);
        form.clearErrors();
        form.reset();
        form.setData('role', 'cashier');
        form.setData('is_active', true);
        form.setData('current_branch_id', branches[0] ? String(branches[0].id) : '');
        form.setData('branch_access_mode', usesBranchAccessControls ? 'all' : 'selected');
        form.setData('branch_ids', hasSingleBranch && branches[0] ? [branches[0].id] : []);
    }

    function startEdit(user: User) {
        setEditing(user);
        form.clearErrors();
        form.setData({
            name: user.name,
            email: user.email,
            role: user.role,
            is_active: user.is_active,
            password: '',
            password_confirmation: '',
            current_branch_id: String(user.current_branch_id ?? branches[0]?.id ?? ''),
            branch_access_mode: usesBranchAccessControls && user.all_branches_access ? 'all' : 'selected',
            branch_ids: user.branch_accesses.length > 0
                ? user.branch_accesses.map((access) => access.branch_id)
                : (user.current_branch_id ? [user.current_branch_id] : []),
        });
    }

    function setBranchAccessMode(mode: 'all' | 'selected') {
        form.setData('branch_access_mode', mode);

        if (mode === 'selected' && form.data.branch_ids.length === 0 && branches[0]) {
            form.setData('branch_ids', [branches[0].id]);
            form.setData('current_branch_id', String(branches[0].id));
        }
    }

    function toggleBranch(branchId: number) {
        const selected = form.data.branch_ids.includes(branchId)
            ? form.data.branch_ids.filter((id) => id !== branchId)
            : [...form.data.branch_ids, branchId];

        form.setData('branch_ids', selected);

        if (! selected.includes(Number(form.data.current_branch_id))) {
            form.setData('current_branch_id', selected[0] ? String(selected[0]) : '');
        }
    }

    function submit(event: FormEvent) {
        event.preventDefault();

        if (editing) {
            form.put(route('users.update', editing.id), {
                preserveScroll: true,
                onSuccess: () => {
                    setEditing(null);
                    form.reset();
                },
            });
            return;
        }

        form.post(route('users.store'), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    }

    function toggleActive(user: User) {
        const action = user.is_active ? 'desactivar' : 'activar';

        if (window.confirm(`¿Quieres ${action} este usuario?`)) {
            router.patch(route('users.toggle-active', user.id), {}, { preserveScroll: true });
        }
    }

    function clearPasswordForm() {
        passwordForm.setDefaults(emptyPassword);
        passwordForm.setData(emptyPassword);
        passwordForm.clearErrors();
        setPasswordVisible(false);
    }

    function openPassword(user: User) {
        clearPasswordForm();
        setPasswordNotice('');
        setResetTarget(user);
    }

    function closePassword() {
        clearPasswordForm();
        setResetTarget(null);
    }

    function submitPassword(event: FormEvent) {
        event.preventDefault();

        if (!resetTarget || passwordSubmission.current) return;

        passwordSubmission.current = true;
        passwordForm.put(route('users.password', resetTarget.id), {
            preserveScroll: true,
            onSuccess: () => {
                setPasswordNotice(`Contraseña actualizada para ${resetTarget.name}.`);
                closePassword();
            },
            onFinish: () => { passwordSubmission.current = false; },
        });
    }

    const availableRoles = editing && !roles.includes(editing.role)
        ? [editing.role, ...roles]
        : roles;
    const roleName = (role: string) => role_options.find((option) => option.key === role)?.name
        ?? roleLabels[role]
        ?? role;

    return (
        <AuthenticatedLayout
            header={<h2 className="text-xl font-semibold text-slate-950">Usuarios</h2>}
        >
            <Head title="Usuarios" />

            <div className="mx-auto max-w-[1800px] space-y-6 px-5 py-5 sm:px-6">
                {passwordNotice && (
                    <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">
                        {passwordNotice}
                    </p>
                )}
                <section className="grid gap-4 md:grid-cols-[280px_1fr]">
                    <div className="rounded-2xl border border-slate-200 bg-white/95 p-5 shadow-[0_8px_30px_rgba(15,23,42,0.06)]">
                        <p className="text-sm font-medium text-slate-500">Usuarios activos</p>
                        <div className="mt-3 flex items-end gap-2">
                            <span className="text-4xl font-bold text-slate-950">{limits.active_users}</span>
                            <span className="pb-1 text-lg font-semibold text-slate-500">/ {limits.max_users}</span>
                        </div>
                        {reachedLimit && (
                            <p className="mt-4 rounded-xl border border-amber-100 bg-amber-50 px-3 py-2 text-sm font-semibold text-amber-700">
                                Límite de usuarios alcanzado.
                            </p>
                        )}
                        {nearLimit && (
                            <p className="mt-4 rounded-xl border border-amber-100 bg-amber-50 px-3 py-2 text-sm font-semibold text-amber-700">
                                Estás cerca del límite de usuarios.
                            </p>
                        )}
                        <InputError message={(form.errors as Record<string, string>).users} className="mt-3" />
                    </div>

                    <form onSubmit={submit} className="rounded-2xl border border-slate-200 bg-white/95 p-5 shadow-[0_8px_30px_rgba(15,23,42,0.06)]">
                        <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h3 className="text-lg font-semibold text-slate-950">
                                    {editing ? 'Editar usuario' : 'Crear usuario'}
                                </h3>
                                <p className="mt-1 text-sm text-slate-500">
                                    Administra los accesos del negocio.
                                </p>
                            </div>
                            {editing && (
                                <button
                                    type="button"
                                    onClick={startCreate}
                                    className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-50"
                                >
                                    Crear usuario
                                </button>
                            )}
                        </div>

                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                            <Field label="Nombre" error={form.errors.name}>
                                <TextInput
                                    className={inputClass}
                                    value={form.data.name}
                                    onChange={(e) => form.setData('name', e.target.value)}
                                />
                            </Field>
                            <Field label="Email" error={form.errors.email}>
                                <TextInput
                                    className={inputClass}
                                    type="email"
                                    value={form.data.email}
                                    disabled={Boolean(editing)}
                                    onChange={(e) => form.setData('email', e.target.value)}
                                />
                            </Field>
                            <Field label="Rol" error={form.errors.role}>
                                <select
                                    className={inputClass}
                                    value={form.data.role}
                                    disabled={editing?.role === 'owner'}
                                    onChange={(e) => form.setData('role', e.target.value)}
                                >
                                    {availableRoles.map((role) => (
                                        <option key={role} value={role}>
                                            {roleName(role)}
                                        </option>
                                    ))}
                                </select>
                            </Field>
                            {!editing && (
                                <>
                                    <Field label="Contraseña" error={form.errors.password}>
                                        <TextInput
                                            className={inputClass}
                                            type="password"
                                            value={form.data.password}
                                            onChange={(e) => form.setData('password', e.target.value)}
                                        />
                                    </Field>
                                    <Field label="Confirmar contraseña" error={form.errors.password_confirmation}>
                                        <TextInput
                                            className={inputClass}
                                            type="password"
                                            value={form.data.password_confirmation}
                                            onChange={(e) => form.setData('password_confirmation', e.target.value)}
                                        />
                                    </Field>
                                </>
                            )}
                            {editing && (
                                <label className="mt-7 flex items-center gap-3 rounded-xl border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-700">
                                    <input
                                        type="checkbox"
                                        checked={form.data.is_active}
                                        onChange={(e) => form.setData('is_active', e.target.checked)}
                                        className="rounded border-slate-300 text-orange-600 shadow-sm focus:ring-orange-500"
                                    />
                                    Usuario activo
                                </label>
                            )}
                        </div>

                        {hasSingleBranch && branches[0] && (
                            <div className="mt-5 rounded-xl border border-slate-200 bg-slate-50/60 p-4 text-sm text-slate-600">
                                Este negocio opera con una sola sucursal: <span className="font-semibold text-slate-800">{branches[0].name}{branches[0].code ? ` (${branches[0].code})` : ''}</span>.
                            </div>
                        )}

                        {usesSimpleBranchSelector && (
                            <div className="mt-5 rounded-xl border border-slate-200 p-4">
                                <Field label="Sucursal" error={form.errors.current_branch_id}>
                                    <select
                                        className={inputClass}
                                        value={form.data.current_branch_id}
                                        onChange={(e) => form.setData('current_branch_id', e.target.value)}
                                    >
                                        <option value="">Selecciona una sucursal</option>
                                        {branches.map((branch) => (
                                            <option key={branch.id} value={branch.id}>
                                                {branch.name}{branch.code ? ` (${branch.code})` : ''}
                                            </option>
                                        ))}
                                    </select>
                                </Field>
                            </div>
                        )}

                        {usesBranchAccessControls && (
                            <div className="mt-5 rounded-xl border border-slate-200 p-4">
                                <p className="text-sm font-medium text-slate-700">Acceso a sucursales</p>
                                <div className="mt-3 flex flex-wrap gap-4 text-sm text-slate-700">
                                    <label className="flex items-center gap-2">
                                        <input
                                            type="radio"
                                            name="branch_access_mode"
                                            checked={form.data.branch_access_mode === 'all'}
                                            onChange={() => setBranchAccessMode('all')}
                                        />
                                        Todas las sucursales
                                    </label>
                                    <label className="flex items-center gap-2">
                                        <input
                                            type="radio"
                                            name="branch_access_mode"
                                            checked={form.data.branch_access_mode === 'selected'}
                                            onChange={() => setBranchAccessMode('selected')}
                                        />
                                        Sucursales seleccionadas
                                    </label>
                                </div>
                                <InputError message={form.errors.branch_access_mode ?? form.errors.branch_ids} className="mt-2" />

                                {form.data.branch_access_mode === 'selected' && (
                                    <div className="mt-4 space-y-3">
                                        <div className="grid gap-2 sm:grid-cols-2">
                                            {branches.map((branch) => (
                                                <label key={branch.id} className="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700">
                                                    <input
                                                        type="checkbox"
                                                        checked={form.data.branch_ids.includes(branch.id)}
                                                        onChange={() => toggleBranch(branch.id)}
                                                    />
                                                    {branch.name}{branch.code ? ` (${branch.code})` : ''}
                                                </label>
                                            ))}
                                        </div>
                                    </div>
                                )}
                                <div className="mt-4">
                                    <Field label="Sucursal activa inicial" error={form.errors.current_branch_id}>
                                        <select
                                            className={inputClass}
                                            value={form.data.current_branch_id}
                                            onChange={(e) => form.setData('current_branch_id', e.target.value)}
                                        >
                                            {activeBranchOptions.map((branch) => (
                                                <option key={branch.id} value={branch.id}>
                                                    {branch.name}{branch.code ? ` (${branch.code})` : ''}
                                                </option>
                                            ))}
                                        </select>
                                    </Field>
                                </div>
                            </div>
                        )}

                        <div className="mt-5 flex gap-3">
                            <button
                                type="submit"
                                disabled={form.processing}
                                className="rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-orange-700 disabled:opacity-50"
                            >
                                Guardar
                            </button>
                            {editing && (
                                <button
                                    type="button"
                                    onClick={startCreate}
                                    className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-50"
                                >
                                    Cancelar
                                </button>
                            )}
                        </div>
                    </form>
                </section>

                <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <div className="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                        <h3 className="text-lg font-semibold text-slate-950">Usuarios del negocio</h3>
                        <button
                            type="button"
                            onClick={startCreate}
                            className="rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-orange-700"
                        >
                            Crear usuario
                        </button>
                    </div>

                    <div className="overflow-x-auto">
                        <table className="min-w-full text-sm">
                            <thead className="bg-slate-50/80 text-left text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th className="px-5 py-3">Nombre</th>
                                    <th className="px-5 py-3">Email</th>
                                    <th className="px-5 py-3">Rol</th>
                                    {branches_enabled && <th className="px-5 py-3">Sucursal</th>}
                                    <th className="px-5 py-3">Estado</th>
                                    <th className="px-5 py-3 text-right">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                {users.map((user) => (
                                    <tr key={user.id} className="border-t border-slate-100 transition hover:bg-orange-50/30">
                                        <td className="px-5 py-3 font-semibold text-slate-950">{user.name}</td>
                                        <td className="px-5 py-3 text-slate-600">{user.email}</td>
                                        <td className="px-5 py-3">
                                            <Badge className="border-orange-100 bg-orange-50 text-orange-700">
                                                {roleName(user.role)}
                                            </Badge>
                                        </td>
                                        {branches_enabled && (
                                            <td className="px-5 py-3 text-slate-600">
                                                {user.current_branch?.name ?? 'Sucursal predeterminada'}
                                            </td>
                                        )}
                                        <td className="px-5 py-3">
                                            <Badge
                                                className={
                                                    user.is_active
                                                        ? 'border-emerald-100 bg-emerald-50 text-emerald-700'
                                                        : 'border-slate-200 bg-slate-100 text-slate-600'
                                                }
                                            >
                                                {user.is_active ? 'Activo' : 'Inactivo'}
                                            </Badge>
                                        </td>
                                        <td className="px-5 py-3 text-right">
                                            <div className="flex flex-wrap justify-end gap-2">
                                                <ActionButton onClick={() => startEdit(user)}>Editar</ActionButton>
                                                {password_reset_user_ids.includes(user.id) && (
                                                    <ActionButton onClick={() => openPassword(user)}>
                                                        Restablecer contraseña
                                                    </ActionButton>
                                                )}
                                                <ActionButton onClick={() => toggleActive(user)}>
                                                    {user.is_active ? 'Desactivar' : 'Activar'}
                                                </ActionButton>
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>

                <Modal
                    show={resetTarget !== null}
                    maxWidth="md"
                    closeable={!passwordForm.processing}
                    onClose={() => {
                        if (!passwordSubmission.current) closePassword();
                    }}
                >
                    {resetTarget && <form onSubmit={submitPassword} className="p-5 sm:p-6">
                        <div className="mb-4">
                            <DialogTitle className="text-lg font-semibold text-slate-950">
                                Restablecer contraseña
                            </DialogTitle>
                            <p className="mt-1 break-words text-sm text-slate-700">
                                <strong>{resetTarget.name}</strong> · {resetTarget.email}
                            </p>
                            <p id="reset-password-requirements" className="mt-2 text-sm text-slate-500">
                                No se enviará un correo. Usa al menos 8 caracteres
                                {password_max_bytes !== null ? ` y como máximo ${password_max_bytes} bytes` : ''}.
                            </p>
                        </div>

                        <div className="space-y-4">
                            {([
                                ['password', 'Nueva contraseña'],
                                ['password_confirmation', 'Confirmar contraseña'],
                            ] as const).map(([field, label]) => (
                                <div key={field}>
                                    <label htmlFor={`reset-${field}`} className="mb-1 block text-sm font-medium text-slate-700">
                                        {label}
                                    </label>
                                    <TextInput
                                        id={`reset-${field}`}
                                        className={inputClass}
                                        type={passwordVisible ? 'text' : 'password'}
                                        autoComplete="new-password"
                                        aria-describedby="reset-password-requirements"
                                        aria-invalid={Boolean(passwordForm.errors[field])}
                                        required
                                        disabled={passwordForm.processing}
                                        value={passwordForm.data[field]}
                                        onChange={(e) => passwordForm.setData(field, e.target.value)}
                                    />
                                    <InputError message={passwordForm.errors[field]} className="mt-1" />
                                </div>
                            ))}
                            <button
                                type="button"
                                onClick={() => setPasswordVisible(!passwordVisible)}
                                className="text-sm font-semibold text-orange-700 hover:text-orange-800"
                            >
                                {passwordVisible ? 'Ocultar contraseñas' : 'Mostrar contraseñas'}
                            </button>
                        </div>

                        <div className="mt-5 flex gap-3">
                            <button
                                type="submit"
                                disabled={passwordForm.processing}
                                className="rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-orange-700 disabled:opacity-50"
                            >
                                Guardar contraseña
                            </button>
                            <button
                                type="button"
                                disabled={passwordForm.processing}
                                onClick={closePassword}
                                className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-50 disabled:opacity-50"
                            >
                                Cancelar
                            </button>
                        </div>
                    </form>}
                </Modal>
            </div>
        </AuthenticatedLayout>
    );
}

const inputClass =
    'w-full rounded-xl border-slate-200 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100 disabled:bg-slate-100 disabled:text-slate-500';

function Field({ label, error, children }: { label: string; error?: string; children: ReactNode }) {
    return (
        <div>
            <label className="text-sm font-medium text-slate-700">{label}</label>
            <div className="mt-1">{children}</div>
            <InputError message={error} className="mt-1" />
        </div>
    );
}

function Badge({ children, className }: { children: ReactNode; className: string }) {
    return (
        <span className={`inline-flex rounded-full border px-2.5 py-1 text-xs font-semibold ${className}`}>
            {children}
        </span>
    );
}

function ActionButton({ children, onClick }: { children: ReactNode; onClick: () => void }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 transition hover:bg-slate-50"
        >
            {children}
        </button>
    );
}
