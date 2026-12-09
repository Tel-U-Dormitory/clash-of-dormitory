import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import PublicLayout from '@/layouts/public-layout';
import { formatDateTime } from '@/lib/format';
import { pillarMeta } from '@/lib/pillars';
import { cn } from '@/lib/utils';
import { type Pillar } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { ArrowRight, Megaphone, UserRound } from 'lucide-react';

interface Props {
    participant: {
        full_name: string;
        nim: string;
        building: string;
        room_number: string;
        major: string;
        status: string;
        status_label: string;
        photo_url: string | null;
    };
    exam: {
        title: string;
        description: string | null;
        status: string;
        scheduled_at: string | null;
        announcement: string | null;
        total_minutes: number;
        sections: { pillar: Pillar; label: string; minutes: number }[];
    } | null;
    attempt: { status: string; submitted_at: string | null } | null;
    results: ParticipantResult[];
    resultsPublished: boolean;
}

interface ParticipantResult {
    exam: { id: number; title: string; scheduled_at: string | null; published_at: string | null };
    score_total: number;
    ranked: boolean;
    rank: number | null;
    cohort_total: number;
    sections: { pillar: Pillar; label: string; score: number; rank: number | null }[];
}

function ResultSummary({ result }: { result: ParticipantResult }) {
    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-end justify-between gap-4 rounded-lg border p-4">
                <div>
                    <p className="text-muted-foreground text-sm">Skor total</p>
                    <p className="text-3xl font-semibold tabular-nums">{result.score_total}</p>
                </div>
                <div className="sm:text-right">
                    <p className="text-muted-foreground text-sm">Peringkat</p>
                    {result.ranked && result.rank !== null ? (
                        <p className="text-3xl font-semibold tabular-nums">
                            #{result.rank}
                            <span className="text-muted-foreground ml-2 text-sm font-normal">dari {result.cohort_total} peserta</span>
                        </p>
                    ) : (
                        <p className="text-muted-foreground text-sm">Tidak diperingkat</p>
                    )}
                </div>
            </div>

            <div className="grid gap-3 sm:grid-cols-4">
                {result.sections.map((s) => {
                    const meta = pillarMeta[s.pillar];
                    return (
                        <div key={s.pillar} className="bg-muted/40 rounded-lg border p-3">
                            <meta.icon className={cn('size-5', meta.text)} />
                            <p className="mt-2 text-sm font-medium">{s.label}</p>
                            <p className="text-xl font-semibold tabular-nums">{s.score}</p>
                            {result.ranked && s.rank !== null && <p className="text-muted-foreground text-xs">Peringkat #{s.rank}</p>}
                        </div>
                    );
                })}
            </div>
        </div>
    );
}

export default function ParticipantDashboard({ participant, exam, attempt, results }: Props) {
    const examAction = (() => {
        if (!exam) return null;
        if (attempt?.status === 'submitted') return { label: 'Lihat ringkasan', href: route('exam.finished') };
        if (attempt) return { label: 'Lanjutkan ujian', href: route('exam.session') };
        return { label: exam.status === 'open' ? 'Masuk ruang ujian' : 'Lihat ruang ujian', href: route('exam.lobby') };
    })();

    return (
        <PublicLayout className="px-4 py-10 sm:px-6">
            <Head title="Beranda Peserta" />

            <div className="mx-auto grid max-w-5xl gap-6 lg:grid-cols-[18rem_1fr]">
                <Card className="h-fit">
                    <CardContent className="flex flex-col items-center text-center">
                        {participant.photo_url ? (
                            <img src={participant.photo_url} alt="" className="size-24 rounded-full border object-cover" />
                        ) : (
                            <div className="bg-muted flex size-24 items-center justify-center rounded-full">
                                <UserRound className="text-muted-foreground size-10" />
                            </div>
                        )}
                        <h1 className="mt-4 text-lg font-semibold">{participant.full_name}</h1>
                        <p className="text-muted-foreground text-sm">{participant.nim}</p>
                        <StatusBadge status={participant.status} label={participant.status_label} className="mt-3" />
                        <dl className="mt-6 grid w-full gap-3 text-left text-sm">
                            {[
                                ['Gedung', participant.building],
                                ['Kamar', participant.room_number],
                                ['Prodi', participant.major],
                            ].map(([k, v]) => (
                                <div key={k} className="flex justify-between gap-3">
                                    <dt className="text-muted-foreground">{k}</dt>
                                    <dd className="text-right font-medium">{v}</dd>
                                </div>
                            ))}
                        </dl>
                        <Button asChild variant="outline" size="sm" className="mt-6 w-full">
                            <Link href={route('participant.profile')}>{participant.photo_url ? 'Edit profil' : 'Lengkapi foto & prestasi'}</Link>
                        </Button>
                    </CardContent>
                </Card>

                <div className="space-y-6">
                    {exam?.announcement && (
                        <div className="border-gold/40 bg-gold/10 flex gap-3 rounded-xl border p-4 text-sm">
                            <Megaphone className="text-gold mt-0.5 size-5 shrink-0" />
                            <p>{exam.announcement}</p>
                        </div>
                    )}

                    <Card>
                        <CardHeader>
                            <CardTitle>{exam ? exam.title : 'Belum ada ujian'}</CardTitle>
                            <CardDescription>
                                {exam
                                    ? `${exam.scheduled_at ? formatDateTime(exam.scheduled_at) + ' · ' : ''}${exam.total_minutes} menit`
                                    : 'Panitia belum menjadwalkan ujian. Cek kembali nanti.'}
                            </CardDescription>
                        </CardHeader>
                        {exam && (
                            <CardContent className="space-y-6">
                                <div className="grid gap-3 sm:grid-cols-4">
                                    {exam.sections.map((s) => {
                                        const meta = pillarMeta[s.pillar];
                                        return (
                                            <div key={s.pillar} className="bg-muted/40 rounded-lg border p-3">
                                                <meta.icon className={cn('size-5', meta.text)} />
                                                <p className="mt-2 text-sm font-medium">{s.label}</p>
                                                <p className="text-muted-foreground text-xs">{s.minutes} menit</p>
                                            </div>
                                        );
                                    })}
                                </div>

                                {examAction && (
                                    <Button asChild size="lg">
                                        <Link href={examAction.href}>
                                            {examAction.label} <ArrowRight />
                                        </Link>
                                    </Button>
                                )}
                            </CardContent>
                        )}
                    </Card>

                    {results.map((result) => (
                        <Card key={result.exam.id}>
                            <CardHeader>
                                <CardTitle>Hasil {result.exam.title}</CardTitle>
                                <CardDescription>
                                    {result.exam.published_at ? `Dipublikasikan ${formatDateTime(result.exam.published_at)}` : 'Hasil seleksi kamu'}
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <ResultSummary result={result} />
                            </CardContent>
                        </Card>
                    ))}
                </div>
            </div>
        </PublicLayout>
    );
}
