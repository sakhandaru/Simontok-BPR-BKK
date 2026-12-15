import WorkQueue from '@/pages/simontok/work-queue/index';

type Task = { id: number; order_no: string; title: string; reason: string; priority: string; branch: string | null; notary: string | null; status: string; created_at: string };

function NotaryWorkQueue({ summary, tasks }: { summary: { total: number; important: number }; tasks: Task[] }) {
    return <WorkQueue summary={summary} tasks={tasks} isNotary />;
}

NotaryWorkQueue.layout = { breadcrumbs: [{ title: 'Pekerjaan saya', href: '/notary/work-queue' }] };

export default NotaryWorkQueue;
