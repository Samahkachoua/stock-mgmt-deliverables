<?php

// Tournées (Sorties › Tournées) : un trajet de camion avec des bons de livraison ou des transferts.
return [
    'title' => 'Tournées',
    'singular' => 'Tournée',
    'subtitle' => 'Trajets de camion : les bons de livraison ou transferts de chacun, son chauffeur, son coût et s’il est payé.',
    'new' => 'Nouvelle tournée',
    'edit_title' => 'Modifier la tournée :reference',
    'on_trip' => 'Tournée',

    'fields' => [
        'type' => 'Tournée pour',
        'date' => 'Date de livraison',
        'warehouse' => 'Entrepôt',
        'driver' => 'Chauffeur',
        'truck' => 'Camion',
        'phone' => 'Téléphone du chauffeur',
        'cost' => 'Coût',
        'payment_status' => 'Paiement',
        'note' => 'Note',
    ],

    'types' => [
        'delivery' => 'Bons de livraison',
        'transfer' => 'Transferts',
    ],

    'payment' => [
        'not_paid' => 'Non payée',
        'paid' => 'Payée',
    ],

    'storage' => [
        'count' => '{1} :status : 1 article|[2,*] :status : :count articles',
        'not_set' => 'Sans statut de stockage',
        'none' => 'Services uniquement',
    ],

    'form' => [
        'subtitle' => 'Choisissez le client, ce que transporte le camion, la date de livraison et l’entrepôt, puis cochez ce qui part sur ce camion.',
        'date_hint' => 'Ce qui part ce jour-là est listé ci-dessous.',
        'change_warning' => 'Tout ce que vous avez coché sera décoché. Changer pour :value ?',
        'change_confirm' => 'Changer et décocher',
        'change_keep' => 'Garder tel quel',
        'type_fixed' => 'Ce que transporte une tournée ne peut plus changer une fois enregistrée.',
        'notes_heading' => 'Bons de livraison',
        'notes_hint' => 'Bons de livraison expédiés ou livrés de ce client pour ce jour, sur aucune autre tournée.',
        'transfers_heading' => 'Transferts',
        'transfers_hint' => 'Transferts de ce client quittant cet entrepôt ce jour-là, en transit ou reçus, sur aucune autre tournée.',
        'tick_all' => 'Tout cocher',
        'untick_all' => 'Tout décocher',
        'choose_customer_first' => 'Choisissez un client pour voir ses bons de livraison.',
        'choose_customer_first_transfers' => 'Choisissez un client pour voir ses transferts.',
        'no_notes_title' => 'Aucun bon de livraison pour ce jour',
        'no_notes_body' => 'Expédiez d’abord les bons de livraison de ce jour, ou choisissez une autre date ou un autre entrepôt.',
        'no_transfers_title' => 'Aucun transfert pour ce jour',
        'no_transfers_body' => 'Expédiez d’abord les transferts quittant cet entrepôt ce jour-là, ou choisissez une autre date ou un autre entrepôt.',
        'details' => 'Détails de la tournée',
        'choose_driver' => 'Choisir un chauffeur',
        'no_drivers' => 'Aucun chauffeur pour l’instant.',
        'add_driver' => 'Ajouter des chauffeurs dans Paramètres',
        'note_placeholder' => 'Facultatif, p. ex. deuxième tour l’après-midi',
        'nothing_ticked' => 'Rien de coché pour l’instant',
        'notes_count' => '{1} 1 bon de livraison|[2,*] :count bons de livraison',
        'transfers_count' => '{1} 1 transfert|[2,*] :count transferts',
    ],

    'notes' => [
        'to_warehouse' => 'Entrepôt de destination',
    ],

    'actions' => [
        'save' => 'Enregistrer la tournée',
        'edit' => 'Modifier',
        'mark_paid' => 'Marquer payée',
        'mark_not_paid' => 'Marquer non payée',
    ],

    'details' => [
        'paid_on' => 'Payée le',
        'notes_heading' => '{0} Bons de livraison|{1} 1 bon de livraison|[2,*] :count bons de livraison',
        'transfers_heading' => '{0} Transferts|{1} 1 transfert|[2,*] :count transferts',
        'no_notes' => 'Aucun bon de livraison sur cette tournée.',
        'no_transfers' => 'Aucun transfert sur cette tournée.',
        'note_no' => 'Bon de livraison',
        'transfer_no' => 'Transfert',
        'location' => 'Lieu',
        'items' => 'Articles',
        'total' => 'Toute la tournée',
    ],

    'list' => [
        'trip' => 'Tournée',
        'location' => 'Lieu',
        'note_no' => 'N° BL / transfert',
        'status' => 'Statut',
        'notes' => 'Sur cette tournée',
        'notes_count' => '{0} Aucun|{1} 1 bon|[2,*] :count bons',
        'footer' => '{1} 1 tournée|[2,*] :count tournées',
        'empty_title' => 'Aucune tournée pour l’instant',
        'empty_body' => 'Utilisez « Nouvelle tournée » pour mettre les bons de livraison ou transferts du jour sur un camion.',
    ],

    'filters' => [
        'driver' => 'Chauffeur',
        'all_drivers' => 'Tous les chauffeurs',
        'all_types' => 'Bons de livraison et transferts',
        'all_payments' => 'Payées et non payées',
        'delivery_from' => 'Date de livraison du',
        'delivery_to' => 'Date de livraison au',
        'search_placeholder' => 'Rechercher tournée, bon de livraison, transfert, chauffeur ou note',
    ],

    'feedback' => [
        'saved' => 'Tournée :reference enregistrée',
        'updated' => 'Tournée :reference mise à jour',
        'paid' => 'Tournée :reference marquée payée',
        'not_paid' => 'Tournée :reference marquée non payée',
        'fix_fields' => '{1} 1 champ à vérifier|[2,*] :count champs à vérifier',
    ],

    'errors' => [
        'cannot_create' => 'Vous n’avez pas l’autorisation de créer des tournées.',
        'cannot_edit' => 'Vous n’avez pas l’autorisation de modifier cette tournée.',
        'customer_required' => 'Choisissez un client.',
        'customer_locked' => 'Le client d’une tournée ne peut pas être changé.',
        'type_required' => 'Choisissez ce que transporte la tournée : bons de livraison ou transferts.',
        'type_locked' => 'Ce que transporte une tournée ne peut pas changer.',
        'warehouse_not_allowed' => 'Choisissez l’un de vos entrepôts.',
        'date_required' => 'Choisissez la date de livraison.',
        'notes_required' => 'Cochez au moins un bon de livraison.',
        'transfers_required' => 'Cochez au moins un transfert.',
        'driver_required' => 'Choisissez un chauffeur.',
        'cost_required' => 'Saisissez le coût.',
        'cost_invalid' => 'Saisissez le coût en chiffres, p. ex. 300 ou 450.50.',
        'note_too_long' => 'La note doit faire moins de :max caractères.',
        'payment_required' => 'Choisissez Payée ou Non payée.',
        'note_elsewhere' => ':reference n’est pas pour ce client, cet entrepôt et ce jour.',
        'note_on_other_trip' => ':reference est déjà sur la tournée :trip.',
        'note_not_available' => ':reference n’est ni expédié ni livré, ou a été annulé entre-temps, et ne peut pas être ajouté.',
        'transfer_not_available' => ':reference n’est ni en transit ni reçu, ou a été annulé entre-temps, et ne peut pas être ajouté.',
        'note_taken_meanwhile' => 'Un élément coché vient d’être mis sur une autre tournée. Vérifiez la liste et enregistrez à nouveau.',
    ],

    'leave' => [
        'title_new' => 'Abandonner cette nouvelle tournée ?',
        'title' => 'Abandonner vos modifications de :reference ?',
    ],
];
