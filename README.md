# kintai-bundle-shift-claim

Bundle officiel **shifts ouverts** de Kintai (slug `shift-claim`, contrat révision 6) : un gérant publie un shift ouvert,
les employés du magasin candidatent, un gérant approuve et le shift est attribué.

## Fonctionnement

- **Shift ouvert** : le noyau n'a pas de shift sans titulaire (`shifts.user_id` n'est pas nul). Un shift ouvert est donc une
  ligne de la table du bundle `shift_claim_ouverts` ; le vrai shift n'est écrit qu'à l'attribution. Le bundle n'écrit jamais
  directement dans `shifts`. Deux sortes : un **créneau libre** (magasin, date, horaires locaux, pause, notes) et un **shift
  cédé** (un shift existant que le gérant met à disposition ; son titulaire le garde jusqu'à l'approbation).
- **Page** `/extensions/shift-claim/ouverts` (menu « Shifts ouverts ») : liste des shifts ouverts à venir des magasins de
  l'utilisateur, formulaire de publication et bouton « Retirer » (permission `shift_claim.publish`, revérifiée par magasin).
- **Candidature** : un type de demande du moteur (`shift-claim.candidature`, champs `ouvert` et `note`). Dépôt, approbation,
  refus, annulation, historique, notifications au gérant et écrans sont ceux du moteur (`/demandes`). Règles côté serveur :
  ouvert existant, encore ouvert, du magasin de la demande (un ouvert d'un autre magasin répond comme un ouvert inconnu),
  pas commencé (fuseau du magasin), candidat affecté au magasin, pas le titulaire du shift cédé, pas de doublon actif.
- **Approbation** : l'attribution passe par `EcritureShifts` du noyau (`creer` pour un créneau libre, `reassigner` pour un shift
  cédé) : droits de l'approbateur (`shifts.create` ou `shifts.update`), chevauchement, absences, journal d'activité, webhook et
  `ShiftEnregistre` sont ceux du noyau. Le message du noyau (chevauchement...) s'affiche sur l'écran de la demande, et rien
  n'est modifié. Puis, toujours dans la transaction du moteur, les autres candidatures en attente du même ouvert sont
  **refusées par le moteur** (`ClotureDemandes::clore`, type `shift-claim.candidature`, donnée `ouvert`) : historique et
  notification de leurs auteurs sont ceux du noyau. Si le noyau refuse la clôture (l'approbateur ne peut pas refuser l'une de
  ces demandes, par exemple parce qu'il en est l'auteur), l'approbation entière est annulée avec un message : jamais de shift
  attribué avec des candidatures perdantes encore en attente. Enfin `ShiftOuvertClos` est émis, après le commit.
- **Concurrence** : deux candidatures approuvées pour le même ouvert : une seule passe (ligne verrouillée puis passage
  `ouvert` -> `pourvu` conditionnel) ; la seconde est refusée avec un message clair et son statut ne change pas.
- **Notifications** : approbateurs, candidat et événements de la demande = noyau ; l'ancien titulaire d'un shift cédé est prévenu
  de l'approbation (`DestinatairesSupplementaires`). Type `shift-claim:ouvert` (`Notificateur`, réglable dans les préférences) :
  publication (membres du magasin pouvant candidater) et retrait (candidats en attente). Les perdants d'un shift pourvu sont
  prévenus par le refus du moteur.

## Limites connues

- **Retrait d'un ouvert** : les candidatures en attente restent « en attente » dans `/demandes` (leurs auteurs sont notifiés,
  une approbation échoue avec un message ; le gérant les refuse, le candidat les annule). Seule l'approbation refuse les
  perdantes automatiquement.
- **Annulation d'une candidature approuvée** : le shift attribué reste en place (à corriger sur le planning).
- **Pas de pré-remplissage** : `/demandes/creer` ne lit pas l'URL ; le candidat saisit le numéro du shift ouvert (affiché sur la page).
- **Chevauchement** : contrôlé à l'approbation par le noyau, pas à la candidature.
- **Droits par magasin** : service `DroitsMagasin` du contrat (révision 6), résolu par le conteneur ; le bundle ne lit plus les
  rôles du noyau.
- Non porté : API REST, formulaire de shift du noyau (`shiftFormSections`, boutons sur la grille), widget et statistiques,
  journal/webhook propres aux publications et retraits, publication en masse, reprise de l'ancienne table `shift_claims`.

## Permissions

`shift_claim.request` (candidater), `shift_claim.approve` (approuver, par magasin ; l'attribution exige en plus `shifts.create` /
`shifts.update` du noyau), `shift_claim.view` (voir la page), `shift_claim.publish` (publier et retirer, par magasin).

## Tests

`../kintai-app/vendor/bin/phpunit` depuis ce dossier (`KINTAI_APP_PATH` pour un autre emplacement du noyau).

## Analyse statique

PHPStan niveau 6, sans baseline (`phpstan.neon`). Le bundle n'a pas de `vendor` : on utilise le binaire de l'application hôte (larastan inclus). Depuis la racine du bundle :

```
KINTAI_APP_PATH=D:/audri/Xamp/htdocs/kintai-app ../kintai-app/vendor/bin/phpstan analyse -c phpstan.neon --no-progress --memory-limit=1G
```
