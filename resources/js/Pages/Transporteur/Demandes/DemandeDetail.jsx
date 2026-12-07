import { Alert, Badge, Card, KeyValue, Meter, SectionTitle, Button, DataTable } from '@/Components/ui';
import { router, usePage } from '@inertiajs/react';
import { Icon } from '@/Components/ui/Icon';
import { ContainerNumber, Plate } from '@/Components/domain';
import {
    DOCS,
    getRdvDocs,
    driverName,
    fmtDateTime,
    fmtDayLong,
    fmtInt,
    formatPhone,
    licenseValid,
    parseContainer,
} from '@/Lib/domain';
import { EVENT_META, opLabel, statusMeta, terminalLabel } from './status';
import { fmtSize } from './helpers';

const slotLabel = (slot) => `${fmtDayLong(`${slot.date}T12:00:00Z`)} · ${slot.start}–${slot.end}`;

function StatusBadge({ status }) {
    const meta = statusMeta(status);
    return <Badge tone={meta.tone} icon={meta.icon}>{meta.label}</Badge>;
}

export default function DemandeDetail({ demande, actions = null }) {
    const { doc_types } = usePage().props;
    const rdvDocs = getRdvDocs(doc_types);
    const status = statusMeta(demande.status);
    const usage = demande.usage || {};
    const docsFor = (truckId) => demande.docs?.[String(truckId)] || {};

    return (
        <div className="flex flex-col gap-5">
            <Card>
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0">
                        <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Référence</p>
                        <h2 className="text-2xl font-bold tracking-tight text-slate-900">{demande.reference}</h2>
                        <p className="mt-1 text-sm text-slate-500">
                            {opLabel(demande.operation)} · {terminalLabel(demande.terminal)}
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <StatusBadge status={demande.status} />
                        {actions}
                    </div>
                </div>

                {/* {demande.pending_documents?.length > 0 && (
                    <div className="mt-3 flex flex-wrap items-center gap-1.5 border-t border-slate-100 pt-3">
                        <span className="text-xs font-medium text-slate-500 mr-1">À valider :</span>
                        {demande.pending_documents.map((p) => (
                            <Badge key={p.id} tone="warn" icon="clock">
                                {p.label}
                                {demande.trucks?.length > 1 && p.position ? ` (Camion ${p.position})` : ''}
                            </Badge>
                        ))}
                    </div>
                )} */}

                {demande.trucks.length > 0 && (
                    <div className="mt-3 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3">
                        <span className="text-xs font-medium text-slate-500">Validation des documents :</span>
                        {demande.trucks.map((truck, index) => {
                            const docs = docsFor(truck.id);
                            const validatedCount = rdvDocs.filter((def) => docs[def.key]?.statut === 'valide').length;
                            const totalTruckDocs = rdvDocs.length;
                            const isAllValidated = validatedCount === totalTruckDocs && totalTruckDocs > 0;

                            return (
                                <Badge
                                    key={truck.id}
                                    tone={isAllValidated ? 'ok' : 'bad'}
                                    icon={isAllValidated ? 'circle-check' : 'file-text'}
                                >
                                    Camion {index + 1}
                                    {truck.vehicle?.tractor ? ` (${truck.vehicle.tractor})` : ''} : {validatedCount}/{totalTruckDocs} validés
                                </Badge>
                            );
                        })}
                    </div>
                )}


                <div className="mt-5">
                    <KeyValue
                        items={[
                            ['Créneau', slotLabel(demande.slot)],
                            ['Camions', `${demande.trucks_count} camion${demande.trucks_count > 1 ? 's' : ''}`],
                            ['Envoyée le', fmtDateTime(demande.submitted_at)],
                            ['Dernière mise à jour', fmtDateTime(demande.updated_at)],
                        ]}
                    />
                </div>

                <div className="mt-5 rounded-xl border border-slate-200 bg-slate-50/60 p-4">
                    <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <span className="font-medium text-slate-800">Occupation du créneau</span>
                        <span className="text-slate-500">
                            {fmtInt(usage.used || 0)} / {fmtInt(usage.capacity || 0)} camions
                        </span>
                    </div>
                    <Meter
                        rate={usage.rate || 0}
                        closed={!usage.capacity}
                        className="mt-2"
                        label={`${fmtInt(usage.used || 0)} camions sur ${fmtInt(usage.capacity || 0)}`}
                    />
                    <p className="mt-2 text-xs text-slate-500">
                        {fmtInt(usage.remaining || 0)} place{usage.remaining > 1 ? 's' : ''} restante{usage.remaining > 1 ? 's' : ''}
                    </p>
                </div>
            </Card>

            {demande.decision ? (
                <Alert
                    tone={demande.status === 'validee' ? 'ok' : 'bad'}
                    title={demande.status === 'validee' ? 'Demande acceptée par l’administration' : 'Demande rejetée'}
                >
                    {demande.decision.reason && <p>Motif : {demande.decision.reason}</p>}
                    {demande.decision.comment && <p>Commentaire : {demande.decision.comment}</p>}
                    <p className="mt-1 text-xs text-slate-500">
                        Décision de {demande.decision.by || 'l’administration'} le {fmtDateTime(demande.decision.at)}
                    </p>
                    {demande.status === 'validee' && (
                        <div className="mt-3 flex flex-col gap-2">
                            {(demande.rdvs || []).length > 0 ? (
                                <div className="flex flex-wrap gap-2">
                                    <Button
                                        size="sm"
                                        icon="qr-code"
                                        onClick={() => router.get(route('transporteur.rdv.index', { q: demande.reference }))}
                                    >
                                        Consulter les rendez-vous & QR ({demande.rdvs.length})
                                    </Button>
                                </div>
                            ) : (
                                <div className="rounded-lg bg-amber-50 p-2.5 text-xs text-amber-800 border border-amber-200">
                                    <p className="font-semibold flex items-center gap-1.5">
                                        <Icon name="clock" size={14} /> Validation des documents requise
                                    </p>
                                    <p className="mt-0.5">
                                        Votre demande est acceptée, mais vos documents sont actuellement en attente de validation par les agents. Le QR code sera généré automatiquement dès que tous les documents seront validés.
                                    </p>
                                </div>
                            )}
                        </div>
                    )}
                </Alert>
            ) : null}

            {demande.status === 'partiellement_validee' && (
                <Alert tone="warn" title="Traitement par camion en cours">
                    <p>Les rendez-vous et QR sont émis individuellement dès qu’un camion est accepté et que ses documents sont validés.</p>
                    <p className="mt-1">Les camions rejetés peuvent être corrigés et renvoyés sans modifier les autres camions.</p>
                </Alert>
            )}

            {demande.cancelled_at ? (
                <Alert tone="neutral" title="Demande annulée">
                    {demande.cancel_reason && <p>Motif : {demande.cancel_reason}</p>}
                    <p className="mt-1 text-xs text-slate-500">Annulée le {fmtDateTime(demande.cancelled_at)}</p>
                </Alert>
            ) : null}

            <Card>
                <SectionTitle icon="truck" aside={<Badge tone="neutral">{demande.trucks.length} camion{demande.trucks.length > 1 ? 's' : ''}</Badge>}>
                    Camions
                </SectionTitle>
                <div className="overflow-x-auto rounded-2xl border border-slate-200 bg-white">
                    <DataTable
                        rows={demande.trucks}
                        caption={`Camions de la demande ${demande.reference}`}
                        columns={[
                            {
                                key: 'ctr',
                                header: 'Conteneur',
                                render: (truck) => {
                                    const number = truck.container?.number;
                                    const parsed = parseContainer(number);

                                    return (
                                        <span className="inline-flex items-center gap-1.5 whitespace-nowrap">
                                            <ContainerNumber value={number} size="sm" placeholder="Vide" />
                                            {number ? (
                                                <Icon
                                                    name={parsed.valid ? 'circle-check' : 'triangle-alert'}
                                                    size={15}
                                                    className={parsed.valid ? 'text-emerald-600' : 'text-amber-500'}
                                                    label={parsed.valid ? 'ISO 6346 valide' : 'ISO 6346 invalide'}
                                                />
                                            ) : null}
                                        </span>
                                    );
                                },
                            },
                            {
                                key: 'iso',
                                header: 'Type ISO',
                                render: (truck) => (
                                    <span className="rounded-md bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-700">
                                        {truck.container?.iso || '—'}
                                    </span>
                                ),
                            },
                            {
                                key: 'bl',
                                header: 'Connaissement',
                                className: 'font-mono text-[13px]',
                                render: (truck) => truck.container?.bl || '—',
                            },
                            {
                                key: 'veh',
                                header: 'Tracteur',
                                render: (truck) => (
                                    <Plate
                                        country={truck.vehicle?.country || 'TG'}
                                        value={truck.vehicle?.tractor}
                                        size="sm"
                                    />
                                ),
                            },
                            {
                                key: 'drv',
                                header: 'Chauffeur',
                                render: (truck) => (
                                    <>
                                        <span className="font-medium text-slate-900">
                                            {driverName(truck.driver)}
                                        </span>
                                        <span className="block text-xs tabular-nums text-slate-500">
                                            {formatPhone(truck.driver?.phone)}
                                        </span>
                                    </>
                                ),
                            },
                            {
                                // Ratio de documents validés sur tous les documents par camion
                                key: 'dcs',
                                header: 'Documents',
                                render: (truck) =>
                                    <span className="font-mono text-[13px] text-slate-700">
                                        {(demande.pending_documents || []).filter(
                                            (p) => (String(p.camion_id) === String(truck.id) || (p.position != null && truck.position != null && p.position === truck.position)) && (p.status === 'valide')).length}/{(demande.pending_documents || []).filter(
                                                (p) => (String(p.camion_id) === String(truck.id) || (p.position != null && truck.position != null && p.position === truck.position))).length} Validé(s)
                                    </span>
                            },
                        ]}
                    />
                </div>
            </Card>

            <Card>
                <div className="flex flex-wrap items-center justify-between gap-3 p-y mb-6">
                    <SectionTitle icon="file-text">Documents par camion</SectionTitle>
                </div>
                <div className="mt-4 flex flex-col gap-4">
                    {(demande.trucks || []).map((truck, index) => {
                        const docs = demande.docs?.[String(truck.id)] || {};
                        const truckPendingDocs = (demande.pending_documents || []).filter(
                            (p) => String(p.camion_id) === String(truck.id) || (p.position != null && p.position === (truck.position ?? index + 1))
                        );

                        return (
                            <div key={truck.id} className="rounded-xl border border-slate-200 p-3">
                                <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                                    <p className="text-sm font-semibold text-slate-900">
                                        Camion {index + 1}
                                        {truck.vehicle?.tractor ? (
                                            <span className="ml-2 font-mono text-xs text-slate-500">{truck.vehicle.tractor}</span>
                                        ) : null}
                                    </p>
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <Badge
                                            tone={truck.review_status === 'validee' ? 'ok' : truck.review_status === 'rejetee' ? 'bad' : 'warn'}
                                            icon={truck.review_status === 'validee' ? 'circle-check' : truck.review_status === 'rejetee' ? 'circle-x' : 'clock'}
                                        >
                                            {truck.review_status === 'validee' ? 'Validé' : truck.review_status === 'rejetee' ? 'Rejeté' : 'En attente'}
                                        </Badge>
                                        {truckPendingDocs.map((p) => (
                                            <Badge
                                                key={p.id}
                                                tone={p.status === 'valide' ? 'ok' : p.status === 'rejete' ? 'warn' : 'neutral'}
                                                icon={p.status === 'valide' ? 'circle-check' : p.status === 'rejete' ? 'triangle-alert' : 'clock'}
                                            >
                                                {p.label}
                                            </Badge>
                                        ))}
                                        {truck.can_resubmit && (
                                            <Button
                                                type="button"
                                                variant="primary"
                                                size="sm"
                                                icon="pencil"
                                                onClick={() => router.get(route('transporteur.demandes.camions.edit', [demande.reference, truck.id]))}
                                            >
                                                Corriger et renvoyer
                                            </Button>
                                        )}
                                    </div>
                                </div>
                                {truck.review_status === 'rejetee' && (
                                    <Alert tone="bad" title="Corrections demandées" className="mb-3">
                                        <p>{truck.rejection_reason}</p>
                                        {truck.rejection_comment && <p className="mt-1">{truck.rejection_comment}</p>}
                                    </Alert>
                                )}
                                <div className="grid gap-2 sm:grid-cols-2">
                                    {rdvDocs.map((doc) => {
                                        const file = docs[doc.key];

                                        return (
                                            <div key={doc.key} className="flex items-center gap-3 rounded-xl border border-slate-200 p-3">
                                                <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-500">
                                                    <Icon name={doc.icon} size={17} />
                                                </span>
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate text-sm font-medium text-slate-800">{doc.label}</p>
                                                    <p className="truncate text-xs text-slate-500">
                                                        {file ? `${file.name} · ${fmtSize(file.size)}` : 'Non fourni'}
                                                    </p>
                                                    {file && (
                                                        <p className="mt-1">
                                                            {file.statut === 'valide' ? (
                                                                <span className="inline-flex items-center gap-1 text-[11px] font-medium text-emerald-700">
                                                                    <Icon name="circle-check" size={12} /> Validé
                                                                </span>
                                                            ) : file.statut === 'rejete' ? (
                                                                <span className="inline-flex items-center gap-1 text-[11px] font-medium text-amber-700">
                                                                    <Icon name="triangle-alert" size={12} /> Rejeté
                                                                </span>
                                                            ) : (
                                                                <span className="inline-flex items-center gap-1 text-[11px] font-medium text-slate-500">
                                                                    <Icon name="clock" size={12} /> En attente de validation
                                                                </span>
                                                            )}
                                                        </p>
                                                    )}
                                                </div>
                                                {file ? (
                                                    <a
                                                        href={file.url}
                                                        className="shrink-0 rounded-lg px-2 py-1 text-sm font-medium text-brand-700 hover:bg-brand-50 hover:underline"
                                                    >
                                                        Télécharger
                                                    </a>
                                                ) : null}
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        );
                    })}

                    {(demande.documents || []).some((file) => file.camion_id === null) ? (
                        <div className="rounded-xl border border-amber-200 bg-amber-50/50 p-3">
                            <p className="mb-2 text-sm font-semibold text-amber-900">Documents hérités (sans camion)</p>
                            <div className="grid gap-2 sm:grid-cols-2">
                                {(demande.documents || []).filter((file) => file.camion_id === null).map((file) => (
                                    <div key={file.id} className="flex items-center gap-3 rounded-xl border border-amber-200 bg-white p-3">
                                        <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-amber-50 text-amber-700">
                                            <Icon name="file-text" size={17} />
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium text-slate-800">{file.name}</p>
                                            <p className="truncate text-xs text-slate-500">
                                                {rdvDocs.find((doc) => doc.key === file.type)?.label || file.label || file.type} · {fmtSize(file.size)}
                                            </p>
                                        </div>
                                        <a
                                            href={file.url}
                                            className="shrink-0 rounded-lg px-2 py-1 text-sm font-medium text-brand-700 hover:bg-brand-50 hover:underline"
                                        >
                                            Télécharger
                                        </a>
                                    </div>
                                ))}
                            </div>
                        </div>
                    ) : null}
                </div>
            </Card>

            {demande.notes || demande.transitaire || demande.mandated?.type ? (
                <Card>
                    <SectionTitle icon="info">Informations complémentaires</SectionTitle>
                    <KeyValue
                        items={[
                            demande.notes ? ['Notes', demande.notes] : null,
                            demande.transitaire ? ['Transitaire', demande.transitaire] : null,
                            demande.mandated?.type === 'entreprise' && demande.mandated.company
                                ? ['Transporteur mandaté', demande.mandated.company]
                                : null,
                            demande.mandated?.type === 'particulier' && (demande.mandated.first || demande.mandated.last)
                                ? ['Transporteur mandaté', `${demande.mandated.first || ''} ${demande.mandated.last || ''}`.trim()]
                                : null,
                            demande.mandated?.phone ? ['Téléphone mandaté', demande.mandated.phone] : null,
                        ]}
                    />
                </Card>
            ) : null}

            <Card>
                <SectionTitle icon="history">Historique</SectionTitle>
                {demande.history.length === 0 ? (
                    <p className="text-sm text-slate-500">Aucun événement enregistré.</p>
                ) : (
                    <ol className="relative flex flex-col gap-4 border-l border-slate-200 pl-5">
                        {demande.history.map((event, index) => {
                            const meta = EVENT_META[event.type] || { label: event.type, tone: 'neutral', icon: 'info' };
                            const label = (event.type === 'document_valide' && event.detail) ? event.detail : meta.label;

                            return (
                                <li key={`${event.type}-${event.at}-${index}`} className="relative">
                                    <span className="absolute -left-[27px] top-0.5 flex h-3 w-3 rounded-full border-2 border-white bg-slate-400" aria-hidden="true" />
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Badge tone={meta.tone} size="sm" icon={meta.icon}>{label}</Badge>
                                        <span className="text-xs text-slate-500">{fmtDateTime(event.at)}</span>
                                    </div>
                                    {event.by ? <p className="mt-1 text-sm text-slate-600">Par {event.by}</p> : null}
                                    {event.detail && event.type !== 'document_valide' ? <p className="mt-0.5 text-sm text-slate-500">{event.detail}</p> : null}
                                </li>
                            );
                        })}
                    </ol>
                )}
            </Card>
        </div>
    );
}
