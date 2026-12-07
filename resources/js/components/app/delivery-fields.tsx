import { Cloud, Download, Waypoints } from 'lucide-react';
import { useState } from 'react';
import { FormField } from '@/components/app/form-field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type DeliveryMode = 'cloudflare' | 'kafka' | 'pull';

type Props = {
    errors: Record<string, string | undefined>;
    /** The blog's current choice; none when creating a blog. */
    defaultMode?: DeliveryMode;
    /** Saved settings without secrets, to prefill the form. */
    defaultConfig?: Record<string, string | null>;
    /** A secret is stored for the current mode: blank fields keep it. */
    hasSecret?: boolean;
};

/**
 * How the blog's frontend receives its events (ADR 0002). Field names are `delivery[...]`, the
 * shape ConfigureDelivery validates.
 */
export function DeliveryFields({
    errors,
    defaultMode,
    defaultConfig = {},
    hasSecret = false,
}: Props) {
    const { t } = useTranslation();
    const [mode, setMode] = useState<DeliveryMode | undefined>(defaultMode);
    const [protocol, setProtocol] = useState(
        defaultConfig.security_protocol ?? 'SASL_SSL',
    );
    const keepSecret = hasSecret && mode === defaultMode;
    const secretPlaceholder = keepSecret
        ? t('Saved. Leave blank to keep it.')
        : undefined;
    const value = (field: string) => defaultConfig[field] ?? '';

    const options: {
        mode: DeliveryMode;
        icon: typeof Cloud;
        title: string;
        description: string;
    }[] = [
        {
            mode: 'cloudflare',
            icon: Cloud,
            title: t('Cloudflare'),
            description: t(
                'For frontends on Cloudflare Workers: events go to an R2 bucket and a Queue.',
            ),
        },
        {
            mode: 'kafka',
            icon: Waypoints,
            title: t('Kafka'),
            description: t(
                'For frontends anywhere else: one ordered stream per blog.',
            ),
        },
        {
            mode: 'pull',
            icon: Download,
            title: t('Pull only'),
            description: t('The frontend fetches events from the sync API.'),
        },
    ];

    return (
        <fieldset className="grid gap-3">
            <legend className="mb-2 text-sm font-medium">
                {t('How does the frontend receive events?')}
            </legend>
            <div className="grid gap-2 sm:grid-cols-3">
                {options.map((option) => (
                    <label
                        key={option.mode}
                        className={cn(
                            'flex cursor-pointer flex-col gap-1 rounded-lg border p-3 text-sm has-focus-visible:ring-3 has-focus-visible:ring-ring/50',
                            mode === option.mode &&
                                'border-primary bg-primary/5',
                        )}
                    >
                        <input
                            type="radio"
                            name="delivery[mode]"
                            value={option.mode}
                            checked={mode === option.mode}
                            onChange={() => setMode(option.mode)}
                            className="sr-only"
                            required
                        />
                        <span className="flex items-center gap-2 font-medium">
                            <option.icon className="size-4" />
                            {option.title}
                        </span>
                        <span className="text-muted-foreground">
                            {option.description}
                        </span>
                    </label>
                ))}
            </div>
            {errors['delivery.mode'] && (
                <p className="text-sm text-destructive">
                    {errors['delivery.mode']}
                </p>
            )}

            {mode === 'cloudflare' && (
                <div className="grid gap-3 sm:grid-cols-2">
                    <FormField
                        id="delivery-account"
                        label={t('Account ID')}
                        error={errors['delivery.account_id']}
                    >
                        <Input
                            id="delivery-account"
                            name="delivery[account_id]"
                            defaultValue={value('account_id')}
                            autoComplete="off"
                            required
                        />
                    </FormField>
                    <FormField
                        id="delivery-bucket"
                        label={t('R2 bucket')}
                        error={errors['delivery.bucket']}
                    >
                        <Input
                            id="delivery-bucket"
                            name="delivery[bucket]"
                            defaultValue={value('bucket')}
                            required
                        />
                    </FormField>
                    <FormField
                        id="delivery-access-key"
                        label={t('Access key ID')}
                        error={errors['delivery.access_key_id']}
                    >
                        <Input
                            id="delivery-access-key"
                            name="delivery[access_key_id]"
                            defaultValue={value('access_key_id')}
                            autoComplete="off"
                            required
                        />
                    </FormField>
                    <FormField
                        id="delivery-secret-key"
                        label={t('Secret access key')}
                        error={errors['delivery.secret_access_key']}
                    >
                        <Input
                            id="delivery-secret-key"
                            name="delivery[secret_access_key]"
                            type="password"
                            autoComplete="new-password"
                            placeholder={secretPlaceholder}
                            required={!keepSecret}
                        />
                    </FormField>
                    <FormField
                        id="delivery-jurisdiction"
                        label={t('Jurisdiction')}
                        hint={t('Only for buckets created in a jurisdiction.')}
                        error={errors['delivery.jurisdiction']}
                    >
                        <Select
                            name="delivery[jurisdiction]"
                            defaultValue={value('jurisdiction') || 'none'}
                        >
                            <SelectTrigger
                                id="delivery-jurisdiction"
                                className="w-full"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="none">
                                    {t('Default')}
                                </SelectItem>
                                <SelectItem value="eu">EU</SelectItem>
                                <SelectItem value="fedramp">FedRAMP</SelectItem>
                            </SelectContent>
                        </Select>
                    </FormField>
                </div>
            )}

            {mode === 'kafka' && (
                <div className="grid gap-3 sm:grid-cols-2">
                    <FormField
                        id="delivery-brokers"
                        label={t('Bootstrap servers')}
                        hint={t('host:port, separated by commas.')}
                        error={errors['delivery.bootstrap_servers']}
                        className="sm:col-span-2"
                    >
                        <Input
                            id="delivery-brokers"
                            name="delivery[bootstrap_servers]"
                            defaultValue={value('bootstrap_servers')}
                            placeholder="broker-1.example.com:9093"
                            required
                        />
                    </FormField>
                    <FormField
                        id="delivery-topic"
                        label={t('Topic')}
                        error={errors['delivery.topic']}
                    >
                        <Input
                            id="delivery-topic"
                            name="delivery[topic]"
                            defaultValue={value('topic')}
                            required
                        />
                    </FormField>
                    <FormField
                        id="delivery-group"
                        label={t('Consumer group (optional)')}
                        hint={t('Lets the console show how far behind it is.')}
                        error={errors['delivery.consumer_group']}
                    >
                        <Input
                            id="delivery-group"
                            name="delivery[consumer_group]"
                            defaultValue={value('consumer_group')}
                        />
                    </FormField>
                    <FormField
                        id="delivery-protocol"
                        label={t('Security')}
                        error={errors['delivery.security_protocol']}
                    >
                        <Select
                            name="delivery[security_protocol]"
                            value={protocol}
                            onValueChange={setProtocol}
                        >
                            <SelectTrigger
                                id="delivery-protocol"
                                className="w-full"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="SASL_SSL">
                                    SASL_SSL
                                </SelectItem>
                                <SelectItem value="SASL_PLAINTEXT">
                                    SASL_PLAINTEXT
                                </SelectItem>
                                <SelectItem value="PLAINTEXT">
                                    PLAINTEXT
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </FormField>
                    {protocol !== 'PLAINTEXT' && (
                        <>
                            <FormField
                                id="delivery-mechanism"
                                label={t('SASL mechanism')}
                                error={errors['delivery.sasl_mechanism']}
                            >
                                <Select
                                    name="delivery[sasl_mechanism]"
                                    defaultValue={
                                        value('sasl_mechanism') ||
                                        'SCRAM-SHA-512'
                                    }
                                >
                                    <SelectTrigger
                                        id="delivery-mechanism"
                                        className="w-full"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="SCRAM-SHA-512">
                                            SCRAM-SHA-512
                                        </SelectItem>
                                        <SelectItem value="SCRAM-SHA-256">
                                            SCRAM-SHA-256
                                        </SelectItem>
                                        <SelectItem value="PLAIN">
                                            PLAIN
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                            </FormField>
                            <FormField
                                id="delivery-username"
                                label={t('Username')}
                                error={errors['delivery.username']}
                            >
                                <Input
                                    id="delivery-username"
                                    name="delivery[username]"
                                    defaultValue={value('username')}
                                    autoComplete="off"
                                    required
                                />
                            </FormField>
                            <FormField
                                id="delivery-password"
                                label={t('Password')}
                                error={errors['delivery.password']}
                            >
                                <Input
                                    id="delivery-password"
                                    name="delivery[password]"
                                    type="password"
                                    autoComplete="new-password"
                                    placeholder={secretPlaceholder}
                                    required={!keepSecret}
                                />
                            </FormField>
                        </>
                    )}
                </div>
            )}

            {mode && mode !== 'pull' && (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'The console tests these settings before saving them. Secrets are stored encrypted and never shown again.',
                    )}
                </p>
            )}
        </fieldset>
    );
}
