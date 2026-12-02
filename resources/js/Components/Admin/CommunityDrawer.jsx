import { useForm } from '@inertiajs/react';
import SlideOver from '@/Components/SlideOver';
import { pickFile } from '@/Utils/fileValidation';

function CreateCommunityDrawer({ onClose }) {
    const form = useForm({
        type: 'agenda',
        title: '',
        content: '',
        event_date: '',
        expires_at: '',
        location: '',
        image: null,
        is_published: true,
    });

    const submit = (e) => {
        e.preventDefault();
        form.post(route('admin.community.store'), { preserveScroll: true });
    };

    return (
        <form id="community-form" onSubmit={submit} className="space-y-5">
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
                <p className="mt-1 text-xs text-slate">Agenda otomatis tidak ditampilkan ke member setelah tanggal ini.</p>
                {form.errors.expires_at && <p className="mt-1 text-xs text-ember">{form.errors.expires_at}</p>}
            </div>

            <div>
                <label className="label" htmlFor="image">Gambar / Banner</label>
                <input id="image" type="file" accept="image/*" className="input" onChange={(e) => pickFile(e, (file) => form.setData('image', file))} />
                {form.errors.image && <p className="mt-1 text-xs text-ember">{form.errors.image}</p>}
            </div>

            <label className="flex items-center gap-3">
                <input type="checkbox" checked={form.data.is_published} onChange={(e) => form.setData('is_published', e.target.checked)} className="h-4 w-4 accent-gold" />
                <span className="text-sm">Terbitkan langsung</span>
            </label>

            <div className="flex justify-end gap-3 pt-2">
                <button type="button" onClick={onClose} className="btn-ghost">Batal</button>
                <button type="submit" className="btn-gold" disabled={form.processing}>
                    {form.processing ? 'Menyimpan…' : 'Simpan Event'}
                </button>
            </div>
        </form>
    );
}

function EditCommunityDrawer({ info, onClose }) {
    const form = useForm({
        type: info.type,
        title: info.title,
        content: info.content,
        event_date: info.event_date || '',
        expires_at: info.expires_at ? String(info.expires_at).slice(0, 10) : '',
        location: info.location || '',
        image: null,
        is_published: Boolean(info.is_published),
    });

    const submit = (e) => {
        e.preventDefault();
        form.put(route('admin.community.update', info.id), { preserveScroll: true });
    };

    return (
        <form id="community-form" onSubmit={submit} className="space-y-5">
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
                <p className="mt-1 text-xs text-slate">Agenda otomatis tidak ditampilkan ke member setelah tanggal ini.</p>
                {form.errors.expires_at && <p className="mt-1 text-xs text-ember">{form.errors.expires_at}</p>}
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

            <div className="flex justify-end gap-3 pt-2">
                <button type="button" onClick={onClose} className="btn-ghost">Batal</button>
                <button type="submit" className="btn-gold" disabled={form.processing}>
                    {form.processing ? 'Menyimpan…' : 'Simpan Perubahan'}
                </button>
            </div>
        </form>
    );
}

export default function CommunityDrawer({ drawer, onClose }) {
    if (!drawer?.mode) return null;

    const meta = {
        create: ['Buat Event', 'Buat agenda event atau aktivitas baru.'],
        edit: ['Edit Event', drawer.info?.title],
    };

    const [title, subtitle] = meta[drawer.mode] || ['', ''];

    return (
        <SlideOver open onClose={onClose} title={title} subtitle={subtitle} width="max-w-2xl">
            {drawer.mode === 'create' && <CreateCommunityDrawer onClose={onClose} />}
            {drawer.mode === 'edit' && <EditCommunityDrawer key={drawer.info?.id} info={drawer.info} onClose={onClose} />}
        </SlideOver>
    );
}
