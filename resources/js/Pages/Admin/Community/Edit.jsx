import { Head, useForm } from '@inertiajs/react';
import AdminLayout from '@/Layouts/AdminLayout';
import { pickFile } from '@/Utils/fileValidation';

export default function CommunityEdit({ info }) {
    const form = useForm({
        type: info.type,
        title: info.title,
        content: info.content,
        event_date: info.event_date || '',
        expires_at: info.expires_at || '',
        location: info.location || '',
        fee: info.fee || '',
        image: null,
        is_published: Boolean(info.is_published),
    });

    const submit = (e) => {
        e.preventDefault();
        form.put(route('admin.community.update', info.id), { preserveScroll: true });
    };

    return (
        <>
            <Head title="Edit Event" />

            <div className="mx-auto max-w-2xl">
                <header>
                    <p className="eyebrow">Event & Aktivitas</p>
                    <h1 className="mt-1 font-display text-3xl font-bold tracking-tight">Edit Event</h1>
                </header>

                <form onSubmit={submit} className="card-surface mt-8 space-y-6 p-6 sm:p-8">
                    <div>
                        <label className="label" htmlFor="title">Judul Acara</label>
                        <input id="title" type="text" className="input" value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} />
                        {form.errors.title && <p className="mt-1 text-xs text-ember">{form.errors.title}</p>}
                    </div>

                    <div>
                        <label className="label" htmlFor="content">Deskripsi / Konten</label>
                        <textarea id="content" rows={6} className="input" value={form.data.content} onChange={(e) => form.setData('content', e.target.value)} />
                        {form.errors.content && <p className="mt-1 text-xs text-ember">{form.errors.content}</p>}
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label className="label" htmlFor="event_date">Tanggal & Waktu Acara</label>
                            <input id="event_date" type="datetime-local" className="input" value={form.data.event_date} onChange={(e) => form.setData('event_date', e.target.value)} />
                        </div>
                        <div>
                            <label className="label" htmlFor="location">Lokasi</label>
                            <input id="location" type="text" className="input" value={form.data.location} onChange={(e) => form.setData('location', e.target.value)} />
                        </div>
                    </div>

                    <div>
                        <label className="label" htmlFor="expires_at">Tanggal Expired Agenda</label>
                        <input id="expires_at" type="date" className="input" value={form.data.expires_at} onChange={(e) => form.setData('expires_at', e.target.value)} />
                        <p className="mt-1 text-xs text-slate">Agenda otomatis tidak ditampilkan ke member setelah tanggal ini. Jika dikosongkan, agenda berakhir pada tanggal acara.</p>
                        {form.errors.expires_at && <p className="mt-1 text-xs text-ember">{form.errors.expires_at}</p>}
                    </div>

                    <div>
                        <label className="label" htmlFor="fee">Biaya Kontribusi — Rupiah</label>
                        <input id="fee" type="number" min="0" className="input" value={form.data.fee} onChange={(e) => form.setData('fee', e.target.value)} placeholder="Kosongkan jika acara gratis" />
                        {form.errors.fee && <p className="mt-1 text-xs text-ember">{form.errors.fee}</p>}
                    </div>

                    <div>
                        <label className="label" htmlFor="image">Ganti Gambar</label>
                        <input id="image" type="file" accept="image/*" className="input" onChange={(e) => pickFile(e, (file) => form.setData('image', file))} />
                        {form.errors.image && <p className="mt-1 text-xs text-ember">{form.errors.image}</p>}
                    </div>

                    <label className="flex items-center gap-3">
                        <input type="checkbox" checked={form.data.is_published} onChange={(e) => form.setData('is_published', e.target.checked)} className="h-4 w-4 accent-gold" />
                        <span className="text-sm">Terbitkan</span>
                    </label>

                    <div className="flex justify-end gap-3">
                        <a href={route('admin.community.index')} className="btn-ghost">Batal</a>
                        <button type="submit" className="btn-gold" disabled={form.processing}>
                            {form.processing ? 'Menyimpan…' : 'Simpan Perubahan'}
                        </button>
                    </div>
                </form>
            </div>
        </>
    );
}

CommunityEdit.layout = (page) => <AdminLayout>{page}</AdminLayout>;
