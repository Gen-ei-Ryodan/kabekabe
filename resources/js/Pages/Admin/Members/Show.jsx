import { Head, Link, router, useForm } from '@inertiajs/react';
import AdminLayout from '@/Layouts/AdminLayout';
import StatusChip from '@/Components/StatusChip';
import Avatar from '@/Components/Avatar';
import InputError from '@/Components/InputError';
import { formatDate, formatRupiah, daysUntil } from '@/Utils/format';

const toDateInput = (value) => (value ? String(value).slice(0, 10) : '');

export default function MemberShow({ member, membership, payments, payment_histories = [], transactions }) {
    const daysLeft = membership?.expires_at ? daysUntil(membership.expires_at) : null;
    const isExpiringSoon = daysLeft !== null && daysLeft >= 0 && daysLeft <= 7;

    const membershipForm = useForm({
        status: membership?.status === 'active' ? 'active' : 'inactive',
        started_at: toDateInput(membership?.started_at),
        expires_at: toDateInput(membership?.expires_at),
    });

    const paymentForm = useForm({
        paid_at: new Date().toISOString().slice(0, 10),
        started_at: toDateInput(membership?.started_at),
        expires_at: toDateInput(membership?.expires_at),
        amount: '',
        method: '',
        notes: '',
    });

    const saveMembership = (e) => {
        e.preventDefault();
        membershipForm.put(route('admin.members.membership', member.id), {
            preserveScroll: true,
        });
    };

    const saveManualPayment = (e) => {
        e.preventDefault();
        paymentForm.post(route('admin.members.payments.store', member.id), {
            preserveScroll: true,
            onSuccess: () => paymentForm.reset('amount', 'method', 'notes'),
        });
    };

    return (
        <>
            <Head title={member.name} />

            <div className="flex flex-col gap-8">
                <header className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex items-center gap-4">
                        <Avatar src={member.avatar_url} name={member.name} tone="dark" className="h-16 w-16 rounded-2xl text-2xl shadow-card" />
                        <div>
                            <h1 className="font-display text-3xl font-bold tracking-tight">{member.name}</h1>
                            <p className="mt-1 font-mono text-sm text-slate">{member.member_code} · {member.email}</p>
                        </div>
                    </div>
                    <div className="flex gap-2">
                        <Link href={route('admin.members.index', { drawer: 'edit', id: member.id })} className="btn-ghost text-xs">Edit</Link>
                        <button
                            onClick={() => {
                                if (confirm('Hapus member ini?')) router.delete(route('admin.members.destroy', member.id));
                            }}
                            className="btn-danger text-xs"
                        >
                            Hapus
                        </button>
                    </div>
                </header>

                <section className="grid gap-4 lg:grid-cols-3">
                    <div className="card-surface p-6 lg:col-span-1">
                        <div className="flex items-center justify-between">
                            <h2 className="font-display text-lg font-bold">Keanggotaan</h2>
                            {membership && (
                                <StatusChip status={membership.status} label={membership.status === 'active' ? 'Aktif' : 'Tidak Aktif'} pulse={membership.status === 'active'} />
                            )}
                        </div>

                        {membership ? (
                            <div className="mt-4 space-y-3">
                                <div className="rounded-xl bg-paper p-3">
                                    <dt className="eyebrow">Paket Saat Ini</dt>
                                    <dd className="mt-1 text-sm font-bold">{membership.plan?.name || '-'}</dd>
                                    {membership.plan?.duration_months && (
                                        <dd className="text-xs text-slate">{membership.plan.duration_months} bulan · {formatRupiah(membership.plan?.price)}</dd>
                                    )}
                                </div>
                                <div className="grid grid-cols-2 gap-3">
                                    <div className="rounded-xl bg-paper p-3">
                                        <dt className="eyebrow">Dimulai</dt>
                                        <dd className="mt-1 font-mono text-xs">{formatDate(membership.started_at)}</dd>
                                    </div>
                                    <div className="rounded-xl bg-paper p-3">
                                        <dt className="eyebrow">Berlaku Hingga</dt>
                                        <dd className="mt-1 font-mono text-xs">{formatDate(membership.expires_at)}</dd>
                                    </div>
                                </div>
                                {daysLeft !== null && (
                                    <div className={`rounded-xl p-3 ${isExpiringSoon ? 'bg-amber-50 border border-amber-200' : 'bg-paper'}`}>
                                        <dt className={`eyebrow ${isExpiringSoon ? 'text-amber-700' : ''}`}>Sisa Masa Aktif</dt>
                                        <dd className={`mt-1 font-mono text-sm font-bold ${isExpiringSoon ? 'text-amber-700' : ''}`}>
                                            {daysLeft >= 0 ? `${daysLeft} hari` : 'Kadaluarsa'}
                                        </dd>
                                    </div>
                                )}
                                <Link
                                    href={route('admin.payments.create')}
                                    method="get"
                                    data={{ member_id: member.id }}
                                    className="btn-gold mt-4 flex w-full items-center justify-center gap-2 text-xs"
                                >
                                    <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" strokeWidth="1.5" stroke="currentColor">
                                        <path strokeLinecap="round" strokeLinejoin="round" d="M12 6v12m-3-2.818l.879.659c1.171.879 3.07.879 4.242 0 1.172-.879 1.172-2.303 0-3.182C13.536 12.219 12.768 12 12 12c-.725 0-1.45-.22-2.003-.659-1.106-.879-1.106-2.303 0-3.182s2.9-.879 4.006 0l.415.33M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    Catat Pembayaran
                                </Link>
                                <Link href={route('admin.members.index', { drawer: 'edit', id: member.id })} className="btn-ink flex w-full justify-center text-xs">Edit Member</Link>
                            </div>
                        ) : (
                            <div className="mt-4 space-y-3">
                                <p className="text-sm text-slate">Belum memiliki keanggotaan aktif.</p>
                                <Link
                                    href={route('admin.payments.create')}
                                    method="get"
                                    data={{ member_id: member.id }}
                                    className="btn-gold flex w-full items-center justify-center gap-2 text-xs"
                                >
                                    Buat Keanggotaan
                                </Link>
                            </div>
                        )}
                    </div>

                    <div className="card-surface p-6 lg:col-span-2">
                        <h2 className="font-display text-lg font-bold">Informasi Kontak</h2>
                        {member.jabatan && member.jabatan !== 'anggota' && (
                            <span className="mt-2 inline-flex rounded-full bg-gold/15 px-3 py-1 text-xs font-semibold text-gold-deep">{member.jabatan === 'wakil_ketua' ? 'Wakil Ketua' : member.jabatan.charAt(0).toUpperCase() + member.jabatan.slice(1)}</span>
                        )}
                        <dl className="mt-4 grid gap-3 sm:grid-cols-2">
                            {[
                                ['Telepon', member.phone || '-'],
                                ['WhatsApp', member.whatsapp || '-'],
                                ['Instagram', member.instagram || '-'],
                                ['Kontak WhatsApp Broadcast', member.broadcast_contact || '-'],
                                ['Perusahaan', member.company || '-'],
                                ['Posisi Usaha', (member.businesses || []).map((business) => business.position).filter(Boolean).join(', ') || '-'],
                                ['Tanggal Lahir', member.birth_date || '-'],
                                ['Transfer Terakhir', member.last_transfer_at || '-'],
                                ['Jenis Kelamin', member.gender === 'male' ? 'Laki-laki' : member.gender === 'female' ? 'Perempuan' : '-'],
                                ['Agama', member.religion || '-'],
                                ['Industri', member.industry || '-'],
                                ['Bergabung', member.created_at],
                            ].map(([label, value]) => (
                                <div key={label} className="rounded-xl bg-paper p-3">
                                    <dt className="eyebrow">{label}</dt>
                                    <dd className="mt-1 text-sm font-medium">{value}</dd>
                                </div>
                            ))}
                        </dl>
                    </div>
                </section>

                <section className="card-surface p-6">
                    <h2 className="font-display text-lg font-bold">Akun Partner Terhubung</h2>
                    <div className="mt-4 grid gap-3 sm:grid-cols-2">
                        {(member.linked_partners || []).length === 0 ? (
                            <p className="text-sm text-slate">Belum ada akun partner yang terhubung.</p>
                        ) : member.linked_partners.map((partner) => (
                            <Link key={partner.id} href={route('admin.partners.show', partner.id)} className="rounded-xl border border-ink/10 bg-paper p-4 hover:border-gold/50">
                                <div className="flex items-start justify-between gap-3">
                                    <p className="font-semibold">{partner.name}</p>
                                    {partner.is_primary_member_business && <span className="shrink-0 rounded-full bg-gold/15 px-2 py-1 text-[10px] font-semibold text-gold-deep">Usaha Pertama · Gratis</span>}
                                </div>
                                <p className="mt-2 text-xs text-slate">{partner.is_primary_member_business ? 'Masa aktif mengikuti member' : 'Masa aktif partner terpisah'}</p>
                                <p className="mt-1 text-xs text-slate">Berlaku hingga: {formatDate(partner.expires_at)}</p>
                            </Link>
                        ))}
                    </div>
                </section>

                <section className="grid gap-6 lg:grid-cols-2">
                    <form onSubmit={saveMembership} className="card-surface p-6 space-y-4">
                        <div>
                            <h2 className="font-display text-lg font-bold">Aktivasi Membership</h2>
                            <p className="mt-1 text-xs text-slate">Atur status aktif dan masa berlaku member secara manual.</p>
                        </div>

                        <div>
                            <label className="label" htmlFor="membership-status">Status</label>
                            <select
                                id="membership-status"
                                className="input"
                                value={membershipForm.data.status}
                                onChange={(e) => membershipForm.setData('status', e.target.value)}
                            >
                                <option value="active">Aktif</option>
                                <option value="inactive">Tidak Aktif</option>
                            </select>
                            <InputError message={membershipForm.errors.status} className="mt-1" />
                        </div>

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label className="label" htmlFor="membership-started">Tanggal Aktif</label>
                                <input
                                    id="membership-started"
                                    type="date"
                                    className="input"
                                    value={membershipForm.data.started_at}
                                    onChange={(e) => membershipForm.setData('started_at', e.target.value)}
                                />
                                <InputError message={membershipForm.errors.started_at} className="mt-1" />
                            </div>
                            <div>
                                <label className="label" htmlFor="membership-expires">Aktif Sampai</label>
                                <input
                                    id="membership-expires"
                                    type="date"
                                    className="input"
                                    value={membershipForm.data.expires_at}
                                    onChange={(e) => membershipForm.setData('expires_at', e.target.value)}
                                />
                                <InputError message={membershipForm.errors.expires_at} className="mt-1" />
                            </div>
                        </div>

                        <button type="submit" disabled={membershipForm.processing} className="btn-ink">
                            {membershipForm.processing ? 'Menyimpan…' : 'Simpan Membership'}
                        </button>
                    </form>

                    <form onSubmit={saveManualPayment} className="card-surface p-6 space-y-4">
                        <div>
                            <h2 className="font-display text-lg font-bold">Riwayat Pembayaran Manual</h2>
                            <p className="mt-1 text-xs text-slate">
                                Catat pembayaran yang diterima di luar sistem. Isi Tanggal Aktif &amp; Aktif Sampai
                                bila pembayaran ini sekaligus mengatur masa aktif member.
                            </p>
                        </div>

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label className="label" htmlFor="payment-date">Tanggal Bayar *</label>
                                <input
                                    id="payment-date"
                                    type="date"
                                    className="input"
                                    value={paymentForm.data.paid_at}
                                    onChange={(e) => paymentForm.setData('paid_at', e.target.value)}
                                />
                                <InputError message={paymentForm.errors.paid_at} className="mt-1" />
                            </div>
                            <div>
                                <label className="label" htmlFor="payment-amount">Nominal (Rp) *</label>
                                <input
                                    id="payment-amount"
                                    type="number"
                                    min="0"
                                    step="1000"
                                    className="input"
                                    value={paymentForm.data.amount}
                                    onChange={(e) => paymentForm.setData('amount', e.target.value)}
                                    placeholder="150000"
                                />
                                <InputError message={paymentForm.errors.amount} className="mt-1" />
                            </div>
                            <div>
                                <label className="label" htmlFor="payment-method">Metode</label>
                                <input
                                    id="payment-method"
                                    className="input"
                                    value={paymentForm.data.method}
                                    onChange={(e) => paymentForm.setData('method', e.target.value)}
                                    placeholder="Transfer Bank / Cash"
                                />
                                <InputError message={paymentForm.errors.method} className="mt-1" />
                            </div>
                            <div>
                                <label className="label" htmlFor="payment-started">Tanggal Aktif (Mulai)</label>
                                <input
                                    id="payment-started"
                                    type="date"
                                    className="input"
                                    value={paymentForm.data.started_at}
                                    onChange={(e) => paymentForm.setData('started_at', e.target.value)}
                                />
                                <InputError message={paymentForm.errors.started_at} className="mt-1" />
                            </div>
                            <div>
                                <label className="label" htmlFor="payment-expires">Aktif Sampai</label>
                                <input
                                    id="payment-expires"
                                    type="date"
                                    className="input"
                                    value={paymentForm.data.expires_at}
                                    onChange={(e) => paymentForm.setData('expires_at', e.target.value)}
                                />
                                <InputError message={paymentForm.errors.expires_at} className="mt-1" />
                            </div>
                        </div>

                        <div>
                            <label className="label" htmlFor="payment-notes">Catatan</label>
                            <textarea
                                id="payment-notes"
                                rows={2}
                                className="input"
                                value={paymentForm.data.notes}
                                onChange={(e) => paymentForm.setData('notes', e.target.value)}
                                placeholder="Catatan pembayaran (opsional)"
                            />
                            <InputError message={paymentForm.errors.notes} className="mt-1" />
                        </div>

                        <button type="submit" disabled={paymentForm.processing} className="btn-gold">
                            {paymentForm.processing ? 'Menyimpan…' : 'Catat Pembayaran'}
                        </button>
                    </form>
                </section>

                {member.hobbies && member.hobbies.length > 0 && (
                    <section className="card-surface p-6">
                        <h2 className="font-display text-lg font-bold">Hobbies</h2>
                        <div className="mt-4 flex flex-wrap gap-2">
                            {member.hobbies.map((hobby, index) => (
                                <span key={index} className="rounded-full bg-ink/5 px-3 py-1 text-xs font-medium text-ink">
                                    {hobby}
                                </span>
                            ))}
                        </div>
                    </section>
                )}

                <section className="grid gap-8 lg:grid-cols-2">
                    <div className="card-surface p-6">
                        <h2 className="font-display text-lg font-bold">Riwayat Bulan Keanggotaan</h2>
                        <p className="mt-1 text-xs text-slate">Tanggal transfer dan bulan yang dibayar dari riwayat impor.</p>
                        <div className="mt-4 max-h-96 space-y-2 overflow-auto">
                            {payment_histories.length === 0 ? (
                                <p className="text-sm text-slate">Belum ada riwayat bulan keanggotaan.</p>
                            ) : payment_histories.map((history) => (
                                <div key={history.id} className="flex items-center justify-between gap-3 rounded-xl border border-ink/10 p-3">
                                    <div>
                                        <p className="text-sm font-semibold">Periode {formatDate(history.covered_month)}</p>
                                        <p className="text-xs text-slate">{history.paid_at ? `Transfer ${formatDate(history.paid_at)}` : history.notes || 'Tanggal transfer tidak dicatat'}</p>
                                    </div>
                                    <span className="shrink-0 rounded-full bg-gold/15 px-2 py-1 text-xs font-semibold text-gold-deep">
                                        {history.entry_type === 'complimentary' ? 'Gratis' : history.entry_type === 'note' ? 'Catatan' : 'Lunas'}
                                    </span>
                                </div>
                            ))}
                        </div>
                    </div>

                    <div className="card-surface p-6">
                        <h2 className="font-display text-lg font-bold">Transaksi Terkini</h2>
                        <div className="mt-4 space-y-3">
                            {transactions.length === 0 ? (
                                <p className="text-sm text-slate">Belum ada transaksi.</p>
                            ) : (
                                transactions.map((t) => (
                                    <Link key={t.id} href={route('admin.transactions.show', t.id)} className="flex items-center justify-between rounded-xl border border-ink/10 p-4 transition-colors hover:bg-paper/60">
                                        <div>
                                            <p className="font-mono text-xs text-slate">{t.transaction_number}</p>
                                            <p className="text-sm font-semibold">{t.partner?.name}</p>
                                        </div>
                                        <p className="font-bold">{formatRupiah(t.net_amount)}</p>
                                    </Link>
                                ))
                            )}
                        </div>
                    </div>

                    {(() => {
                        const partner = transactions[0]?.partner;
                        if (!partner || (!partner.total_belanja && !partner.diskon1 && !partner.diskon2 && !partner.diskon3)) return null;
                        return (
                            <div className="card-surface p-6">
                                <h2 className="font-display text-lg font-bold">Info Vendor — {partner.name}</h2>
                                <div className="mt-4 grid gap-3 sm:grid-cols-2">
                                    {[
                                        ['Total Belanja', partner.total_belanja],
                                        ['Diskon 1', partner.diskon1],
                                        ['Diskon 2', partner.diskon2],
                                        ['Diskon 3', partner.diskon3],
                                    ].filter(([, v]) => v).map(([label, value]) => (
                                        <div key={label} className="rounded-xl bg-paper p-3">
                                            <dt className="eyebrow">{label}</dt>
                                            <dd className="mt-1 text-sm font-medium">{value}</dd>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        );
                    })()}

                    <div className="card-surface p-6">
                        <div className="flex items-center justify-between">
                            <h2 className="font-display text-lg font-bold">Riwayat Pembayaran</h2>
                            <Link href={route('admin.payments.index')} className="text-xs font-medium text-gold hover:underline">Lihat Semua</Link>
                        </div>
                        <div className="mt-4 space-y-3">
                            {payments.length === 0 ? (
                                <p className="text-sm text-slate">Belum ada pembayaran.</p>
                            ) : (
                                payments.map((p) => (
                                    <Link key={p.id} href={route('admin.payments.show', p.id)} className="flex items-center justify-between rounded-xl border border-ink/10 p-4 transition-colors hover:bg-paper/60">
                                        <div>
                                            <p className="text-sm font-semibold">{formatRupiah(p.amount)}</p>
                                            <p className="font-mono text-xs text-slate">{p.plan?.name || '-'} · {formatDate(p.created_at)}</p>
                                        </div>
                                        <StatusChip status={p.status} label={p.status} />
                                    </Link>
                                ))
                            )}
                        </div>
                    </div>
                </section>
            </div>
        </>
    );
}

MemberShow.layout = (page) => <AdminLayout>{page}</AdminLayout>;
