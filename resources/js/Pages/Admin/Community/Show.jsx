import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Scanner } from '@yudiel/react-qr-scanner';
import AdminLayout from '@/Layouts/AdminLayout';
import StatusChip from '@/Components/StatusChip';
import { formatDate, formatRupiah } from '@/Utils/format';

export default function CommunityShow({ event, members }) {
    const [activeTab, setActiveTab] = useState('attendance');
    const [memberSearch, setMemberSearch] = useState('');

    const memberForm = useForm({ member_id: '' });
    const nonMemberForm = useForm({ name: '', phone: '', email: '' });

    const handleScan = (decodedText) => {
        const token = String(decodedText || '').trim().replace(/^https?:\/\/[^/]+\//, '').split('/').pop();
        if (!token) return;
        router.post(route('admin.community.attendance.scan', event.id), { token }, {
            preserveScroll: true,
        });
    };

    const handleMemberAttendance = (e) => {
        e.preventDefault();
        memberForm.post(route('admin.community.attendance.store', event.id), {
            preserveScroll: true,
            onSuccess: () => {
                memberForm.reset('member_id');
                setMemberSearch('');
            },
        });
    };

    const handleNonMember = (e) => {
        e.preventDefault();
        nonMemberForm.post(route('admin.community.attendance.store', event.id), {
            preserveScroll: true,
            onSuccess: () => nonMemberForm.reset(),
        });
    };

    const attendedMemberIds = event.member_attendees.map((a) => a.member_id);

    return (
        <>
            <Head title={event.title} />

            <div className="flex flex-col gap-8">
                <header className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <p className="eyebrow">Event & Aktivitas</p>
                        <h1 className="mt-1 font-display text-3xl font-bold tracking-tight">{event.title}</h1>
                        <p className="mt-2 text-sm text-slate">
                            {formatDate(event.event_date, true)} · {event.location || 'Lokasi belum ditentukan'}
                        </p>
                        <p className="mt-1 text-xs text-slate">
                            Expired: {event.expires_at || event.event_date ? formatDate(event.expires_at || event.event_date) : 'Tidak ada batas otomatis'}
                        </p>
                    </div>
                    <div className="flex gap-2">
                        <Link href={route('admin.community.index')} className="btn-ghost text-xs">Kembali</Link>
                        <Link href={route('admin.community.index', { drawer: 'edit', id: event.id })} className="btn-ink text-xs">Edit</Link>
                    </div>
                </header>

                <div className="grid gap-4 sm:grid-cols-3">
                    <div className="card-surface p-4">
                        <p className="eyebrow">Status</p>
                        <StatusChip
                            status={event.is_expired ? 'expired' : event.is_published ? 'active' : 'inactive'}
                            label={event.is_expired ? 'Expired' : event.is_published ? 'Diterbitkan' : 'Draf'}
                            pulse={event.is_published && !event.is_expired}
                        />
                    </div>
                    <div className="card-surface p-4">
                        <p className="eyebrow">Biaya Kontribusi</p>
                        <p className="font-display text-2xl font-bold">{event.fee ? formatRupiah(event.fee) : 'Gratis'}</p>
                    </div>
                    <div className="card-surface p-4">
                        <p className="eyebrow">Total Kehadiran</p>
                        <p className="font-display text-2xl font-bold">{event.member_attendees.length + event.non_member_attendees.length}</p>
                    </div>
                </div>

                <div className="border-b border-ink/10">
                    <div className="flex gap-2">
                        {[
                            { key: 'attendance', label: 'Presensi Kehadiran' },
                            { key: 'non_members', label: 'Peserta Non-Member' },
                        ].map((tab) => (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => setActiveTab(tab.key)}
                                className={`relative px-4 py-2 text-sm font-medium transition-colors ${activeTab === tab.key ? 'text-ink' : 'text-slate hover:text-ink'}`}
                            >
                                {tab.label}
                                {activeTab === tab.key && <span className="absolute inset-x-0 bottom-0 h-0.5 rounded-full bg-gold" />}
                            </button>
                        ))}
                    </div>
                </div>

                {activeTab === 'attendance' && (
                    <div className="flex flex-col gap-6">
                        <div className="grid gap-4 lg:grid-cols-2">
                            <div className="card-surface p-5">
                                <h3 className="font-display font-bold">Pindai Kartu Member</h3>
                                <p className="mt-1 text-xs text-slate">Arahkan kamera ke kode QR pada kartu digital member.</p>
                                <div className="mt-3 overflow-hidden rounded-2xl border border-ink/10 bg-ink">
                                    <Scanner onScan={(result) => { const first = Array.isArray(result) ? result[0] : result; handleScan(first?.rawValue || first?.toString()); }} constraints={{ facingMode: 'environment' }} formats={['qr_code']} styles={{ container: { height: 280 } }} />
                                </div>
                            </div>

                            <div className="card-surface p-5">
                                <h3 className="font-display font-bold">Input Manual Member</h3>
                                <p className="mt-1 text-xs text-slate">Ketik nama atau kode anggota untuk mencatat kehadiran.</p>
                                
                                <form onSubmit={handleMemberAttendance} className="mt-3 space-y-3">
                                    <div className="relative">
                                        <input
                                            type="text"
                                            className="input w-full"
                                            placeholder="Ketik nama atau kode (mis. MMB-00001)..."
                                            value={memberSearch}
                                            onChange={(e) => setMemberSearch(e.target.value)}
                                        />
                                        
                                        {memberSearch.trim() && (
                                            <div className="mt-2 max-h-48 overflow-y-auto rounded-xl border border-ink/10 bg-white shadow-md divide-y divide-ink/5">
                                                {members
                                                    .filter(
                                                        (m) =>
                                                            (m.name && m.name.toLowerCase().includes(memberSearch.toLowerCase())) ||
                                                            (m.member_code && m.member_code.toLowerCase().includes(memberSearch.toLowerCase()))
                                                    )
                                                    .slice(0, 15)
                                                    .map((m) => {
                                                        const isAttended = attendedMemberIds.includes(m.id);
                                                        const isSelected = String(memberForm.data.member_id) === String(m.id);
                                                        return (
                                                            <div
                                                                key={m.id}
                                                                className={`flex items-center justify-between px-3.5 py-2.5 transition-colors ${
                                                                    isAttended
                                                                        ? 'bg-slate-50 opacity-60 cursor-not-allowed'
                                                                        : isSelected
                                                                        ? 'bg-gold/15 cursor-pointer font-semibold'
                                                                        : 'hover:bg-gold/10 cursor-pointer'
                                                                }`}
                                                                onClick={() => {
                                                                    if (!isAttended) {
                                                                        memberForm.setData('member_id', String(m.id));
                                                                        setMemberSearch(`${m.name} (${m.member_code})`);
                                                                    }
                                                                }}
                                                            >
                                                                <div>
                                                                    <span className="text-sm font-medium text-ink">{m.name}</span>
                                                                    <span className="text-xs text-slate ml-2 font-mono">{m.member_code}</span>
                                                                </div>
                                                                {isAttended ? (
                                                                    <span className="text-[10px] font-bold text-sage-deep bg-sage/15 px-2 py-0.5 rounded-full">
                                                                        Sudah Hadir
                                                                    </span>
                                                                ) : isSelected ? (
                                                                    <span className="text-[10px] font-bold text-gold-deep bg-gold/20 px-2 py-0.5 rounded-full">
                                                                        Terpilih
                                                                    </span>
                                                                ) : null}
                                                            </div>
                                                        );
                                                    })}
                                            </div>
                                        )}
                                    </div>

                                    <div className="flex items-center justify-between pt-1">
                                        {memberForm.data.member_id ? (
                                            <span className="text-xs text-gold-deep font-semibold">
                                                Member siap dicatat
                                            </span>
                                        ) : (
                                            <span className="text-xs text-slate">
                                                Pilih member dari hasil pencarian di atas
                                            </span>
                                        )}
                                        <button
                                            type="submit"
                                            className="btn-gold text-xs"
                                            disabled={memberForm.processing || !memberForm.data.member_id}
                                        >
                                            {memberForm.processing ? 'Mencatat…' : 'Catat Kehadiran'}
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <form onSubmit={handleNonMember} className="card-surface p-5">
                            <h3 className="font-display font-bold">Presensi Non-Member</h3>
                            <div className="mt-3 grid gap-3 sm:grid-cols-3">
                                <input type="text" className="input" placeholder="Nama" value={nonMemberForm.data.name} onChange={(e) => nonMemberForm.setData('name', e.target.value)} />
                                <input type="text" className="input" placeholder="No. Telepon / WhatsApp" value={nonMemberForm.data.phone} onChange={(e) => nonMemberForm.setData('phone', e.target.value)} />
                                <input type="email" className="input" placeholder="Email" value={nonMemberForm.data.email} onChange={(e) => nonMemberForm.setData('email', e.target.value)} />
                            </div>
                            <button type="submit" className="btn-ink mt-3 text-xs" disabled={nonMemberForm.processing || !nonMemberForm.data.name}>Catat Non-Member</button>
                        </form>

                        <div className="card-surface overflow-x-auto p-5">
                            <div className="flex items-center justify-between gap-3">
                                <h3 className="font-display font-bold">Daftar Kehadiran</h3>
                                <a href={route('admin.community.attendance.export', event.id)} className="btn-gold text-xs">Export Absensi</a>
                            </div>
                            <table className="mt-3 w-full text-left text-sm">
                                <thead className="border-b border-ink/10">
                                    <tr>
                                        <th className="table-head px-2 py-2">Nama</th>
                                        <th className="table-head px-2 py-2">Kategori</th>
                                        <th className="table-head px-2 py-2">Kontak / ID</th>
                                        <th className="table-head px-2 py-2">Waktu Hadir</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-ink/5">
                                    {event.member_attendees.length === 0 && event.non_member_attendees.length === 0 ? (
                                        <tr><td colSpan={4} className="px-2 py-4 text-center text-sm text-slate">Belum ada kehadiran tercatat.</td></tr>
                                    ) : (
                                        <>
                                            {event.member_attendees.map((a) => (
                                                <tr key={a.id}>
                                                    <td className="px-2 py-2 font-semibold">{a.name}</td>
                                                    <td className="px-2 py-2"><span className="chip border border-gold/30 bg-gold/15 text-gold-deep">Member</span></td>
                                                    <td className="px-2 py-2 font-mono text-xs">{a.member_code}</td>
                                                    <td className="px-2 py-2 text-slate">{formatDate(a.scanned_at, true)}</td>
                                                </tr>
                                            ))}
                                            {event.non_member_attendees.map((n) => (
                                                <tr key={n.id}>
                                                    <td className="px-2 py-2 font-semibold">{n.name}</td>
                                                    <td className="px-2 py-2"><span className="chip border border-slate/30 bg-slate/15 text-slate">Non-Member</span></td>
                                                    <td className="px-2 py-2 text-xs">{n.phone || n.email || '-'}</td>
                                                    <td className="px-2 py-2 text-slate">{formatDate(n.attended_at, true)}</td>
                                                </tr>
                                            ))}
                                        </>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {activeTab === 'non_members' && (
                    <div className="card-surface p-5">
                        <h3 className="font-display font-bold">Peserta Non-Member</h3>
                        <table className="mt-3 w-full text-left text-sm">
                            <thead className="border-b border-ink/10">
                                <tr>
                                    <th className="table-head px-2 py-2">Nama</th>
                                    <th className="table-head px-2 py-2">Telepon</th>
                                    <th className="table-head px-2 py-2">Email</th>
                                    <th className="table-head px-2 py-2">Hadir</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-ink/5">
                                {event.non_member_attendees.length === 0 ? (
                                    <tr><td colSpan={4} className="px-2 py-4 text-center text-sm text-slate">Belum ada data peserta non-member.</td></tr>
                                ) : (
                                    event.non_member_attendees.map((n) => (
                                        <tr key={n.id}>
                                            <td className="px-2 py-2 font-semibold">{n.name}</td>
                                            <td className="px-2 py-2">{n.phone || '-'}</td>
                                            <td className="px-2 py-2">{n.email || '-'}</td>
                                            <td className="px-2 py-2">{n.attended ? 'Ya' : 'Tidak'}</td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </>
    );
}

CommunityShow.layout = (page) => <AdminLayout>{page}</AdminLayout>;
