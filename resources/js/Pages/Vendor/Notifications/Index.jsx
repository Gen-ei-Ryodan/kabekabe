import { Head, Link, router } from '@inertiajs/react';
import VendorLayout from '@/Layouts/VendorLayout';
import { formatDate } from '@/Utils/format';

function NotificationIndex({ notifications }) {
    return <><Head title="Notifikasi Partner" /><div className="mx-auto max-w-4xl space-y-5">
        <header className="flex items-end justify-between gap-3"><div><p className="eyebrow">Pusat Notifikasi</p><h1 className="mt-1 font-display text-3xl font-bold">Notifikasi</h1></div><button onClick={() => router.post(route('vendor.notifications.read-all'))} className="btn-ghost text-xs">Tandai semua dibaca</button></header>
        {notifications.data.length ? notifications.data.map((item) => <button key={item.id} onClick={() => router.post(route('vendor.notifications.read', item.id))} className="card-surface block w-full p-4 text-left"><div className="flex items-center justify-between gap-3"><strong>{item.title}</strong><span className="text-xs text-slate">{formatDate(item.created_at, true)}</span></div><p className="mt-1 text-sm text-slate">{item.body}</p><span className="mt-2 inline-block text-xs font-semibold text-gold-deep">{item.read_at ? 'Sudah dibaca' : 'Baru'}</span></button>) : <div className="card-surface p-6 text-sm text-slate">Belum ada notifikasi.</div>}
        {notifications.links?.length > 0 && <div className="flex flex-wrap gap-2">{notifications.links.map((link, index) => link.url ? <Link key={index} href={link.url} className="btn-ghost text-xs" dangerouslySetInnerHTML={{ __html: link.label }} /> : null)}</div>}
    </div></>;
}

NotificationIndex.layout = (page) => <VendorLayout>{page}</VendorLayout>;
export default NotificationIndex;
