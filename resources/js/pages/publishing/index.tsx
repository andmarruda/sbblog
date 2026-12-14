import { Form, Link, router } from '@inertiajs/react';
import {
    Copy,
    KeyRound,
    ListTree,
    Play,
    Plus,
    RefreshCw,
    Send,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ConfirmDialog } from '@/components/app/confirm-dialog';
import {
    DeliveryFields,
    type DeliveryMode,
} from '@/components/app/delivery-fields';
import { EmptyState } from '@/components/app/empty-state';
import { FormField } from '@/components/app/form-field';
import { PageHeader } from '@/components/app/page-header';
import { SettingsSection } from '@/components/app/settings-section';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { useBlogRoute } from '@/hooks/use-blog-route';
import { useTranslation } from '@/hooks/use-translation';
import { events } from '@/routes/publishing';
import {
    destroy as destroyFrontend,
    store as storeFrontend,
    token,
} from '@/routes/publishing/frontends';
import { update as updateDelivery } from '@/routes/publishing/delivery';
import { store as buildSnapshot } from '@/routes/publishing/snapshots';
import {
    destroy as destroyTransport,
    resume,
    store as storeTransport,
    test,
    update as updateTransport,
} from '@/routes/publishing/transports';

type Props = {
    latestSequence: number;
    frontends: {
        id: string;
        name: string;
        base_url: string;
        store_adapter: string;
        last_acked_sequence: number;
        behind: number;
        last_sync_at: string | null;
        core_version: string | null;
    }[];
    snapshots: {
        id: string;
        up_to_sequence: number;
        size_bytes: number;
        created_at: string | null;
    }[];
    transports: {
        id: string;
        driver: string;
        url: string | null;
        health_url: string | null;
        enabled: boolean;
        status: 'active' | 'suspended';
        max_attempts: number | null;
        effective_max_attempts: number;
        failed_attempts: number;
        next_attempt_at: string | null;
        suspended_at: string | null;
        last_dispatched_sequence: number;
        behind: number;
        last_error: string | null;
        last_error_at: string | null;
        deliveries: {
            id: number;
            from_sequence: number;
            to_sequence: number;
            attempt: number;
            succeeded: boolean;
            http_status: number | null;
            error: string | null;
            duration_ms: number;
            created_at: string | null;
        }[];
        consumer_position: number | null;
        consumer_lag: number | null;
        consumer_progress_at: string | null;
        consumer_checked_at: string | null;
        consumer_stalled: boolean;
    }[];
    delivery: {
        mode: DeliveryMode;
        transport: Props['transports'][number] | null;
        config: Record<string, string | null>;
        has_secret: boolean;
    };
    defaultMaxAttempts: number;
    storeAdapters: string[];
    syncUrl: string;
    newToken: { frontend?: string; transport?: string; token: string } | null;
};

function Secret({ label, value }: { label: string; value: string }) {
    const { t } = useTranslation();

    return (
        <Alert>
            <KeyRound />
            <AlertDescription className="space-y-2">
                <p>{label}</p>
                <div className="flex gap-2">
                    <code className="flex-1 overflow-x-auto rounded bg-muted px-2 py-1 text-xs">
                        {value}
                    </code>
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => {
                            void navigator.clipboard.writeText(value);
                            toast.success(t('Copied.'));
                        }}
                    >
                        <Copy />
                        {t('Copy')}
                    </Button>
                </div>
            </AlertDescription>
        </Alert>
    );
}

type Transport = Props['transports'][number];

function TransportRow({
    transport,
    label,
    defaultMaxAttempts,
    removeTitle,
}: {
    transport: Transport;
    label: string;
    defaultMaxAttempts: number;
    removeTitle: string;
}) {
    const { t, formatDate, formatNumber } = useTranslation();
    const args = useBlogRoute();

    return (
        <li className="space-y-2 p-3">
            <div className="flex flex-wrap items-center gap-3">
                <p className="min-w-0 flex-1 truncate font-mono text-sm">
                    {label}
                </p>
                {transport.status === 'suspended' && (
                    <Badge variant="destructive">{t('Suspended')}</Badge>
                )}
                {transport.behind > 0 && (
                    <Badge variant="outline">
                        {t(':count events behind', {
                            count: formatNumber(transport.behind),
                        })}
                    </Badge>
                )}
                <Switch
                    checked={transport.enabled}
                    aria-label={t('Enabled')}
                    onCheckedChange={(enabled) =>
                        router.patch(
                            updateTransport({
                                ...args,
                                eventTransport: transport.id,
                            }),
                            { enabled },
                            { preserveScroll: true },
                        )
                    }
                />
                <Select
                    value={
                        transport.max_attempts === null
                            ? 'default'
                            : String(transport.max_attempts)
                    }
                    onValueChange={(value) =>
                        router.patch(
                            updateTransport({
                                ...args,
                                eventTransport: transport.id,
                            }),
                            {
                                max_attempts:
                                    value === 'default' ? null : Number(value),
                            },
                            { preserveScroll: true },
                        )
                    }
                >
                    <SelectTrigger size="sm" aria-label={t('Attempts')}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="default">
                            {t(':count attempts (default)', {
                                count: defaultMaxAttempts,
                            })}
                        </SelectItem>
                        {Array.from(
                            { length: 10 },
                            (_, index) => index + 1,
                        ).map((count) => (
                            <SelectItem key={count} value={String(count)}>
                                {t(':count attempts', {
                                    count,
                                })}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                {transport.status === 'suspended' && (
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() =>
                            router.post(
                                resume({
                                    ...args,
                                    eventTransport: transport.id,
                                }),
                                {},
                                { preserveScroll: true },
                            )
                        }
                    >
                        <Play />
                        {t('Resume')}
                    </Button>
                )}
                <Button
                    variant="ghost"
                    size="sm"
                    onClick={() =>
                        router.post(
                            test({
                                ...args,
                                eventTransport: transport.id,
                            }),
                            {},
                            { preserveScroll: true },
                        )
                    }
                >
                    <Send />
                    {t('Send test')}
                </Button>
                <ConfirmDialog
                    trigger={
                        <Button
                            variant="ghost"
                            size="icon"
                            aria-label={t('Delete')}
                        >
                            <Trash2 />
                        </Button>
                    }
                    title={removeTitle}
                    confirmLabel={t('Remove')}
                    destructive
                    onConfirm={() =>
                        router.delete(
                            destroyTransport({
                                ...args,
                                eventTransport: transport.id,
                            }),
                            { preserveScroll: true },
                        )
                    }
                />
            </div>
            {transport.last_error && (
                <p className="text-sm text-destructive">
                    {formatDate(transport.last_error_at, true)}:{' '}
                    {transport.last_error}
                </p>
            )}
            {transport.status === 'active' && transport.next_attempt_at && (
                <p className="text-sm text-muted-foreground">
                    {t('Attempt :attempt of :max at :time.', {
                        attempt: transport.failed_attempts + 1,
                        max: transport.effective_max_attempts,
                        time: formatDate(transport.next_attempt_at, true),
                    })}
                </p>
            )}
            {transport.status === 'suspended' && (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Suspended since :time. The destination is checked every 5 minutes and delivery resumes from event :sequence.',
                        {
                            time: formatDate(transport.suspended_at, true),
                            sequence: transport.last_dispatched_sequence + 1,
                        },
                    )}
                </p>
            )}
            {transport.consumer_lag !== null && (
                <p
                    className={
                        transport.consumer_stalled
                            ? 'text-sm text-destructive'
                            : 'text-sm text-muted-foreground'
                    }
                >
                    {transport.consumer_stalled
                        ? t(
                              'The consumer is :count events behind and has not moved since :time.',
                              {
                                  count: formatNumber(transport.consumer_lag),
                                  time: formatDate(
                                      transport.consumer_progress_at,
                                      true,
                                  ),
                              },
                          )
                        : t('Consumer: :count events behind, checked :time.', {
                              count: formatNumber(transport.consumer_lag),
                              time: formatDate(
                                  transport.consumer_checked_at,
                                  true,
                              ),
                          })}
                </p>
            )}
            {transport.deliveries.length > 0 && (
                <details className="text-sm">
                    <summary className="cursor-pointer text-muted-foreground">
                        {t('Delivery log (:count)', {
                            count: transport.deliveries.length,
                        })}
                    </summary>
                    <ul className="mt-2 space-y-1 font-mono text-xs">
                        {transport.deliveries.map((delivery) => (
                            <li
                                key={delivery.id}
                                className={
                                    delivery.succeeded
                                        ? 'text-muted-foreground'
                                        : 'text-destructive'
                                }
                            >
                                {formatDate(delivery.created_at, true)} · #
                                {delivery.from_sequence}–{delivery.to_sequence}{' '}
                                ·{' '}
                                {t('attempt :attempt', {
                                    attempt: delivery.attempt,
                                })}{' '}
                                · {delivery.http_status ?? '—'} ·{' '}
                                {delivery.duration_ms} ms
                                {delivery.error && ` · ${delivery.error}`}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </li>
    );
}

export default function Publishing({
    latestSequence,
    frontends,
    snapshots,
    transports,
    delivery,
    defaultMaxAttempts,
    storeAdapters,
    syncUrl,
    newToken,
}: Props) {
    const { t, formatDate, formatNumber } = useTranslation();
    const args = useBlogRoute();
    const [adapter, setAdapter] = useState(storeAdapters[0] ?? 'sqlite');
    const [adding, setAdding] = useState(false);
    const [changingDelivery, setChangingDelivery] = useState(false);
    const primary = delivery.transport;
    const destination =
        delivery.mode === 'cloudflare'
            ? `r2://${delivery.config.bucket ?? ''}`
            : delivery.mode === 'kafka'
              ? `${delivery.config.topic ?? ''} @ ${delivery.config.bootstrap_servers ?? ''}`
              : '';

    return (
        <>
            <PageHeader
                title={t('Publishing')}
                description={t(
                    'Frontends read this blog from its event log. :count events so far.',
                    { count: formatNumber(latestSequence) },
                )}
                actions={
                    <Button variant="outline" asChild>
                        <Link href={events(args)}>
                            <ListTree />
                            {t('Event log')}
                        </Link>
                    </Button>
                }
            />

            {newToken?.frontend && (
                <Secret
                    label={t(
                        'Sync token for the new frontend. Copy it now: it will not be shown again.',
                    )}
                    value={newToken.token}
                />
            )}
            {newToken?.transport && (
                <Secret
                    label={t(
                        'Webhook signing secret. Copy it now: it will not be shown again.',
                    )}
                    value={newToken.token}
                />
            )}

            <SettingsSection
                title={t('Delivery')}
                description={
                    delivery.mode === 'cloudflare'
                        ? t(
                              "Events are written to R2; a Cloudflare Queue wakes the blog's Worker.",
                          )
                        : delivery.mode === 'kafka'
                          ? t(
                                'Events are produced to Kafka, keyed by blog, in order.',
                            )
                          : t(
                                'Pull only: the frontend fetches events from the sync API.',
                            )
                }
            >
                <div>
                    <Dialog
                        open={changingDelivery}
                        onOpenChange={setChangingDelivery}
                    >
                        <DialogTrigger asChild>
                            <Button variant="outline">
                                {t('Change delivery')}
                            </Button>
                        </DialogTrigger>
                        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                            <DialogHeader>
                                <DialogTitle>{t('Delivery')}</DialogTitle>
                            </DialogHeader>
                            <Form
                                action={updateDelivery(args)}
                                options={{ preserveScroll: true }}
                                onSuccess={() => setChangingDelivery(false)}
                                className="grid gap-4"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <DeliveryFields
                                            errors={errors}
                                            defaultMode={delivery.mode}
                                            defaultConfig={delivery.config}
                                            hasSecret={delivery.has_secret}
                                        />
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'A new destination starts after the latest event; its consumer loads the latest snapshot first.',
                                            )}
                                        </p>
                                        <DialogFooter>
                                            <Button
                                                type="submit"
                                                disabled={processing}
                                            >
                                                {t('Save')}
                                            </Button>
                                        </DialogFooter>
                                    </>
                                )}
                            </Form>
                        </DialogContent>
                    </Dialog>
                </div>
                {primary && (
                    <ul className="rounded-lg border">
                        <TransportRow
                            transport={primary}
                            label={destination}
                            defaultMaxAttempts={defaultMaxAttempts}
                            removeTitle={t(
                                'Stop pushing events? The blog falls back to pull only.',
                            )}
                        />
                    </ul>
                )}
            </SettingsSection>

            <SettingsSection
                title={t('Frontends')}
                description={t(
                    'Sites that render this blog. They pull :url with their token.',
                    { url: syncUrl },
                )}
            >
                <Dialog open={adding} onOpenChange={setAdding}>
                    <DialogTrigger asChild>
                        <Button className="w-fit">
                            <Plus />
                            {t('Add frontend')}
                        </Button>
                    </DialogTrigger>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>{t('Add frontend')}</DialogTitle>
                        </DialogHeader>
                        <Form
                            action={storeFrontend(args)}
                            transform={(data) => ({
                                ...data,
                                store_adapter: adapter,
                            })}
                            options={{ preserveScroll: true }}
                            className="grid gap-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <FormField
                                        id="frontend-name"
                                        label={t('Name')}
                                        error={errors.name}
                                    >
                                        <Input
                                            id="frontend-name"
                                            name="name"
                                            required
                                        />
                                    </FormField>
                                    <FormField
                                        id="frontend-url"
                                        label={t('Address')}
                                        error={errors.base_url}
                                    >
                                        <Input
                                            id="frontend-url"
                                            name="base_url"
                                            type="url"
                                            placeholder="https://"
                                            required
                                        />
                                    </FormField>
                                    <FormField
                                        id="frontend-adapter"
                                        label={t('Storage')}
                                        error={errors.store_adapter}
                                    >
                                        <Select
                                            value={adapter}
                                            onValueChange={setAdapter}
                                        >
                                            <SelectTrigger
                                                id="frontend-adapter"
                                                className="w-full"
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {storeAdapters.map((option) => (
                                                    <SelectItem
                                                        key={option}
                                                        value={option}
                                                    >
                                                        {option}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </FormField>
                                    <DialogFooter>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {t('Add frontend')}
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
                {frontends.length === 0 ? (
                    <EmptyState
                        title={t('No frontends yet')}
                        description={t(
                            'Add the site that will show this blog to readers.',
                        )}
                    />
                ) : (
                    <ul className="divide-y rounded-lg border">
                        {frontends.map((frontend) => (
                            <li
                                key={frontend.id}
                                className="flex flex-wrap items-center gap-3 p-3"
                            >
                                <div className="min-w-0 flex-1">
                                    <p className="font-medium">
                                        {frontend.name}
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        {[
                                            frontend.base_url,
                                            frontend.store_adapter,
                                            frontend.core_version &&
                                                `core ${frontend.core_version}`,
                                            frontend.last_sync_at
                                                ? t('Last sync :date', {
                                                      date: formatDate(
                                                          frontend.last_sync_at,
                                                          true,
                                                      ),
                                                  })
                                                : t('Never synced'),
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                </div>
                                {frontend.behind === 0 ? (
                                    <Badge variant="secondary">
                                        {t('Up to date')}
                                    </Badge>
                                ) : (
                                    <Badge variant="destructive">
                                        {t(':count events behind', {
                                            count: formatNumber(
                                                frontend.behind,
                                            ),
                                        })}
                                    </Badge>
                                )}
                                <ConfirmDialog
                                    trigger={
                                        <Button variant="ghost" size="sm">
                                            <RefreshCw />
                                            {t('New token')}
                                        </Button>
                                    }
                                    title={t('Replace the sync token?')}
                                    description={t(
                                        'The current token stops working at once. Update the frontend with the new one.',
                                    )}
                                    confirmLabel={t('Replace')}
                                    onConfirm={() =>
                                        router.post(
                                            token({
                                                ...args,
                                                frontend: frontend.id,
                                            }),
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                />
                                <ConfirmDialog
                                    trigger={
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('Delete')}
                                        >
                                            <Trash2 />
                                        </Button>
                                    }
                                    title={t('Remove :name?', {
                                        name: frontend.name,
                                    })}
                                    confirmLabel={t('Remove')}
                                    destructive
                                    onConfirm={() =>
                                        router.delete(
                                            destroyFrontend({
                                                ...args,
                                                frontend: frontend.id,
                                            }),
                                            { preserveScroll: true },
                                        )
                                    }
                                />
                            </li>
                        ))}
                    </ul>
                )}
            </SettingsSection>

            <SettingsSection
                title={t('Snapshots')}
                description={t(
                    'New frontends load the latest snapshot, then the events after it. Built every night.',
                )}
            >
                <Button
                    variant="outline"
                    className="w-fit"
                    onClick={() =>
                        router.post(
                            buildSnapshot(args),
                            {},
                            { preserveScroll: true },
                        )
                    }
                >
                    {t('Build snapshot now')}
                </Button>
                {snapshots.length > 0 && (
                    <ul className="divide-y rounded-lg border text-sm">
                        {snapshots.map((snapshot) => (
                            <li
                                key={snapshot.id}
                                className="flex justify-between gap-2 p-3"
                            >
                                <span>
                                    {t('Up to event :sequence', {
                                        sequence: formatNumber(
                                            snapshot.up_to_sequence,
                                        ),
                                    })}
                                </span>
                                <span className="text-muted-foreground">
                                    {formatDate(snapshot.created_at, true)} ·{' '}
                                    {formatNumber(
                                        Math.round(snapshot.size_bytes / 1024),
                                    )}{' '}
                                    KB
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </SettingsSection>

            <SettingsSection
                title={t('Webhooks')}
                description={t(
                    'Push every new event to a URL, signed with HMAC-SHA256. A failing webhook is retried with backoff, then suspended until it answers again; no event is skipped.',
                )}
            >
                <Form
                    action={storeTransport(args)}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    className="flex flex-col gap-2 sm:flex-row"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="flex-1">
                                <Input
                                    name="url"
                                    type="url"
                                    placeholder="https://example.com/sbblog-webhook"
                                    aria-label={t('Webhook URL')}
                                    aria-invalid={errors.url ? true : undefined}
                                    required
                                />
                                {errors.url && (
                                    <p className="mt-1 text-sm text-destructive">
                                        {errors.url}
                                    </p>
                                )}
                            </div>
                            <div className="flex-1">
                                <Input
                                    name="health_url"
                                    type="url"
                                    placeholder={t(
                                        'Health check URL (optional)',
                                    )}
                                    aria-label={t(
                                        'Health check URL (optional)',
                                    )}
                                    aria-invalid={
                                        errors.health_url ? true : undefined
                                    }
                                />
                                {errors.health_url && (
                                    <p className="mt-1 text-sm text-destructive">
                                        {errors.health_url}
                                    </p>
                                )}
                            </div>
                            <Button type="submit" disabled={processing}>
                                <Plus />
                                {t('Add webhook')}
                            </Button>
                        </>
                    )}
                </Form>
                {transports.length > 0 && (
                    <ul className="divide-y rounded-lg border">
                        {transports.map((transport) => (
                            <TransportRow
                                key={transport.id}
                                transport={transport}
                                label={transport.url ?? ''}
                                defaultMaxAttempts={defaultMaxAttempts}
                                removeTitle={t('Remove this webhook?')}
                            />
                        ))}
                    </ul>
                )}
            </SettingsSection>
        </>
    );
}

Publishing.layout = {
    breadcrumbs: [{ title: 'Publishing' }],
};
