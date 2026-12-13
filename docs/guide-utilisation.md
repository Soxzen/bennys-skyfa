# Guide d'utilisation — Site du Benny's

Le site remplace le Trello, le Notion, le Google Sheet de compta et la feuille des heures. Il tient en trois pages, **Garage**, **Équipe** et **Compta**, plus les **Heures** et les **Réglages**.

Chacun ne voit que ce que son grade autorise : si un bouton décrit ici n'apparaît pas chez toi, c'est que ton grade n'a pas la permission (à régler dans **Réglages → Permissions**).

**Règle d'or : presque tout se défait.** Une petite action affiche « Action faite · **Annuler** » pendant quelques minutes. Pour le reste, il y a le **journal d'activité** et la **corbeille** (voir la dernière partie).

---

## 1. Se connecter et s'inscrire

1. Ouvre le site et clique sur **Se connecter avec Discord**. Il faut être sur le serveur Discord du Benny's.
2. **Première fois** : remplis ton **dossier** (prénom et nom RP, téléphone, date de naissance, UUID, RIB, lien du permis, un créneau horaire pour chaque jour).
   - **UUID** : ton ID Skyfa, visible en bas à droite de l'écran en jeu ou dans le F4. Chiffres uniquement.
   - **Permis** : un lien direct vers l'image (qui finit par `.png`, `.jpg`…), hébergée sur un site d'images comme Imgur. Les liens Discord sont refusés : ils expirent.
   - **Photo de profil** (facultatif) : par défaut, le site affiche ta photo Discord. Tu peux mettre à la place le lien d'une image (https, pas Discord). Tu la changeras plus tard depuis ta fiche.
3. Ton dossier passe **en attente**. Tu peux le modifier tant qu'un gradé ne l'a pas traité. Une fois validé, tu as accès au site.
4. Après l'embauche, un bandeau te demande de **passer ta visite médicale** : ajoute le lien de l'image depuis ta fiche (page Équipe).

**Tu travaillais déjà au Benny's avant le site ?** Remplis quand même le dossier, avec ton vrai UUID. Un gradé le rattachera à ta fiche reprise de Notion : tu gardes ton grade et ta date d'arrivée.

**Thème jour / nuit** : le bouton rond à côté de ton nom, en haut à droite, passe de *automatique* (le site suit le réglage de ton appareil, c'est le choix par défaut) à *jour*, puis à *nuit*. Le choix est mémorisé pour ton compte, sur tous tes appareils.

---

## 2. Garage : la pointeuse et le tableau de dispatch

C'est la page d'accueil, à laisser ouverte. Elle se met à jour toute seule.

### Pointer

La barre **Mon service**, en haut :

- **Prendre le service** : ta pastille arrive dans la zone d'accueil (Atelier par défaut) et le chrono démarre.
- **Pause** : le temps de pause ne compte pas. **Au bout de 10 minutes de pause** (réglable), le service se termine automatiquement, **à l'heure du début de la pause**. Appuie sur **Reprendre** avant.
- **Fin de service** : ta pastille repart dans « Hors service ».

Seuls ces boutons font pointer. Le total de tes heures de la semaine s'affiche dans la barre.

### Le tableau

- Le **bandeau** donne le nombre de personnes en service, en intervention et en pause, ainsi que la **fréquence radio** (modifiable par les gradés).
- Chaque **zone** (Atelier, Interventions, Haut gradé, stands) montre les pastilles des personnes présentes, triées par grade.
- **Déplacer sa pastille** d'une zone à l'autre (glisser-déposer) ne change rien aux heures : c'est seulement de l'affectation. Déplacer celle d'un autre demande une permission (la direction par défaut).
- Glisser une pastille vers **Hors service** demande confirmation : cela termine le service de la personne.
- **Attendus sur le créneau** : qui devrait être là maintenant et n'a pas encore pointé.
- **Nouveau stand** (permission « Gérer les zones et stands ») : la carte à droite du tableau crée un stand avec son nom et sa photo, sans passer par les Réglages.
- **Vérifier une couverture** : tape le nom d'une entreprise ou d'un client. Le site répond **Couvert**, **Non couvert** ou **Expiré**, d'après les fiches contrat.

### Corriger un pointage (gradés)

Depuis le Garage ou le tableau des heures : **ajouter un pointage oublié**, **modifier un début ou une fin**, **lancer un service** pour quelqu'un avec une heure passée, **terminer le service** de quelqu'un. Un **motif est obligatoire** et tout est noté au journal.

---

## 3. Heures : le tableau de la semaine

Une grille **employés × jours**, regroupée par créneau, avec une section pour les grades sans créneau. Les jours affichés sont ceux de la **semaine de compta** : de son début à son « Arrêt du pointage » (un jour appartient à la semaine qui contient son midi). Avant le démarrage de la compta, la grille va du lundi au dimanche. Après une coupure, les jours suivants s'affichent comme « semaine suivante » en attendant la clôture.

Une **semaine clôturée** s'affiche **figée** : ses cases et son quota sont ceux de la clôture. Changer le quota ou les créneaux ensuite ne la modifie pas.

Chaque employé soumis au créneau doit faire **1 h 30 par jour à l'intérieur de son créneau** (hors pauses). Le reste de ses heures compte pour la prime, pas pour le quota.

| Couleur | Signification |
| --- | --- |
| Vert | Quota atteint |
| Rouge | Quota raté |
| Jaune | Absence justifiée |
| Violet | Parti (licenciement, démission, mort RP) |

Un **clic sur une case** ouvre les pointages du jour : on peut les corriger (motif obligatoire), en ajouter, ou poser une **absence justifiée** (le jour ne compte plus comme raté).

### Absences

- **L'employé demande** une absence pour un **jour à venir ou une période** (champs « Du » et « Au », jusqu'à 31 jours d'affilée, de demain à deux mois à l'avance), avec un motif : depuis la page **Équipe → Absences**, depuis sa fiche (« Demander une absence ») ou en cliquant sur la case du premier jour dans le tableau des heures. Les jours déjà couverts par une absence sont sautés. Il peut retirer sa demande tant qu'elle est en attente.
- **Un gradé** (permission « Poser une absence justifiée ») **valide ou refuse** la demande, avec un commentaire facultatif : page **Équipe → Absences** (badge dans le menu) ou case d'un des jours. Une demande sur plusieurs jours se traite **d'un coup**. On ne valide pas sa propre demande.
- Tant qu'elle n'est pas validée, la demande **ne compte pas** : le quota du jour reste dû. Une fois validée, la case passe en jaune.
- Pour un jour passé, l'employé prévient un gradé, qui pose l'absence directement depuis le tableau des heures (champ « Jusqu'au » pour plusieurs jours).

---

## 4. Équipe : les employés

Le tableau des employés, avec des filtres (pôle, grade, créneau, statut). Les **inscriptions en attente** sont en tête, avec un badge. Un clic sur une ligne ouvre la **fiche** dans un panneau sur le côté.

### Traiter une inscription

Dans la fiche d'un dossier en attente :

- **Valider l'inscription** : choisis le grade. La date d'arrivée est celle de la validation.
- **Refuser le dossier** : le motif (facultatif) est montré au joueur, qui peut renvoyer un dossier.
- **Rattacher à cette fiche** : si le joueur était déjà employé et a été importé depuis Notion, le site affiche « Ce dossier correspond à un employé importé de Notion ». Rattache-le **plutôt que de le valider** : il retrouve sa fiche, son grade et sa date d'arrivée, et ses créneaux sont repris du dossier.

Le site signale aussi quand le même compte Discord a déjà eu un personnage (départ, mort RP…).

### La fiche

- **Infos** : grade, arrivée, téléphone, naissance, UUID, RIB, permis, visite médicale. L'employé modifie lui-même ses informations, sauf son créneau. **Photo de profil** : lien d'une image, ou vide pour reprendre la photo Discord.
- **Créneaux** : l'employé **demande un changement**. L'ancien créneau reste en vigueur jusqu'à la validation par un gradé. Un gradé peut aussi **attribuer les créneaux directement** (motif obligatoire).
- **Heures** de la semaine.
- **Discipline** :
  - **Poser un avertissement** : son type indique s'il retire de l'argent (malus appliqué sur le salaire de la semaine, avant le plafond). Choisis **« Autre (motif libre) »** pour un avertissement hors des types prévus. Le champ **Malus** (facultatif) remplace le malus du type par le montant de ton choix (0 = aucun malus). Après un certain délai, le site propose de le passer **inactif**.
  - Au-delà du nombre d'avertissements actifs prévu, le site **propose le licenciement** : on peut **passer outre**.
  - **Poser une félicitation** : une simple trace, ou une **prime** ajoutée au salaire de la semaine.
- **Historique** : périodes d'embauche, grades, anciens personnages. L'historique des primes n'est visible qu'avec la permission.
- **Actions** :
  - **Changer de grade** ;
  - **Déclarer un départ** (licenciement, démission, mort RP). Le salaire de la semaine suit la règle des Réglages → Départs, modifiable au cas par cas. Après une mort RP, le personnage est clos : le joueur peut déposer un nouveau dossier ;
  - **Annuler le départ** (réintégration) ou **Réembaucher** plus tard (une nouvelle période d'embauche commence).

Rien n'est supprimé : un employé parti passe en archive avec tout son historique.

---

## 5. Compta

La compta fonctionne **par semaine**. Le seul chiffre à saisir à la main est le **CA des factures clients** : tout le reste est calculé.

### Démarrer la compta (une seule fois)

**Compta → Démarrer la compta** : indique le **début de la première semaine** et le **solde du compte en jeu** à ce moment-là. Les semaines de l'ancien Google Sheet ne sont pas reprises.

### Pendant la semaine

- **CA des factures** : à saisir (ou mettre à jour) quand tu veux.
- **Contrats de la semaine** : coche **payé** quand l'argent est arrivé (ou parti). Un paiement compte dans la semaine où il est coché. La page **Contrats** liste les fiches contrat et les **impayés**, avec le nombre de semaines de retard.
- **Dépenses** : les dépenses fixes réapparaissent chaque semaine, à cocher quand elles sont payées. Ajoute les dépenses exceptionnelles et les **dons**. **Seul ce qui est coché « payé » compte.**
- **Salaires** : prime variable calculée sur les heures, **prime fixe** à saisir pour la direction, **bonus**, félicitations et malus. Un montant peut être **forcé** à la main, avec un motif. Le plafond s'applique ensuite, sauf si tu coches **« Ignorer le plafond »** : le montant forcé est alors versé en entier. Le plafond dépend du palier. **Clique n'importe où sur la ligne** d'un employé pour ouvrir son panneau : prime, bonus, montant forcé, et aussi **avertissement** ou **félicitation** sans quitter la compta.
- En haut, les **chiffres du formulaire d'impôts**, chacun avec un bouton **Copier**.
- Le champ facultatif **solde réel en jeu** affiche l'écart avec le **solde théorique B** (A + recettes − dépenses, avant salaires et impôt).
- **En cas d'écart**, « Appliquer le solde réel » (permission de forcer un montant, motif obligatoire) remplace B par le solde réel : plafonds, salaires versés, impôt et solde final repartent du vrai montant du compte. « Revenir au solde calculé » l'annule.

### Clôturer la semaine, pas à pas

1. **Arrêt du pointage** (en fin de semaine) : le site enregistre l'heure de coupure. Les heures d'avant comptent pour cette semaine, celles d'après pour la suivante. Les employés restent en service sans rien faire. L'heure se corrige avec **Modifier l'heure de coupure**, et se défait avec **Annuler la coupure**.
2. **Saisie** : remplis le CA, les primes fixes, les bonus. Coche les contrats et les dépenses payés. Renseigne le solde réel en jeu.
3. **Vérifier avant de clôturer** : le site liste ce qui cloche (primes fixes vides, contrats ou dépenses non cochés, écart avec le solde réel…) et affiche un **récapitulatif**. **Revenir à la saisie** pour corriger.
4. **Clôturer la semaine** : coche la confirmation. Tout est figé, avec les réglages du moment (taux, quotas, paliers). La semaine suivante est créée avec, pour début, l'heure de coupure.
5. **Exporter en PDF** : le fichier s'appelle `compta-bennys-JJ-MM-AAAA-au-JJ-MM-AAAA.pdf`.

**Une erreur dans une semaine clôturée ?** **Rouvrir la semaine** (permission dédiée, motif obligatoire). On rouvre **la plus récente d'abord**. Le site montre ce qui va changer, et le compte de début de la semaine suivante suit.

### Impôts et règles fiscales

Menu **Compta → Impôts**. Tout le calcul de l'impôt se règle là, sans toucher au code.

**Jeux de règles.** Chaque jeu a un nom et une **date d'entrée en vigueur**. Une semaine applique les règles en vigueur **à sa fin** (heure de coupure, ou maintenant si elle n'est pas coupée). Les semaines clôturées gardent leurs règles de l'époque.

**Quand le système d'impôt du serveur change :**
1. Cliquer **Préparer un changement** : les règles en vigueur sont copiées, avec une date d'effet au lundi suivant.
2. Modifier la copie (nom, date, impôts), puis **Enregistrer les règles**.
3. Vérifier avec la **Simulation** en bas de la page (semaine en cours, ou montants saisis à la main).
4. Le jour venu, la nouvelle règle s'applique toute seule. Si elle tombe en pleine semaine, la vérification avant clôture le signale ; on peut choisir les règles d'une semaine précise dans son calcul (ligne « E. Impôt », liste « Règles »).

**Ce qu'on règle pour chaque impôt :**
- **La base** (somme imposée) : CA, CA des factures seul, bénéfice avant ou après salaires, compte avant frais (C), solde après frais (B), solde après frais et salaires (D)… ou une somme composée librement (chaque montant de la semaine : ajouté, retiré ou ignoré).
- **La somme sur laquelle on lit le palier** : la même, ou une autre (ex. palier lu sur le CA, taux appliqué au bénéfice).
- **Les seuils** : « jusqu'à » (premier seuil atteint) ou « à partir de » (dernier seuil dépassé).
- **Le calcul** : un seul taux sur toute la base, ou **par tranches** (chaque tranche à son taux).
- **Hors barème** : au-delà du dernier seuil « jusqu'à » (ou sous le premier « à partir de ») : taux le plus proche, ou 0 %.
- **Les paliers** : seuil, taux, et un **montant fixe** facultatif (forfait).
- **Options** : abattement, impôt minimum (éventuellement dû même sans bénéfice), impôt maximum, arrondi (au plus proche, au-dessus, en dessous ; au dollar, à 10, 100 ou 1 000 $).

On peut avoir **plusieurs impôts** (ex. une taxe sur le CA et un impôt sur le bénéfice) : ils se calculent dans l'ordre et s'additionnent ; un impôt peut déduire ceux placés au-dessus. Un impôt peut être désactivé sans être supprimé.

**Plafond de salaire.** Dans les règles : la somme sur laquelle on lit le palier (C par défaut), « à partir de » ou « jusqu'à », et hors barème (palier le plus proche, pas de plafond, ou plafond à 0). Les **montants** par niveau se règlent dans **Paliers de plafond** sur la page Compta. Deux paliers ne peuvent pas avoir le même seuil.

**Formulaire d'impôts.** Les champs en couleur en haut de la Compta (libellé, aide, montant) se règlent aussi dans les règles : ajout, retrait, ordre.

Tout est tracé dans le journal et annulable ; un jeu de règles supprimé va à la corbeille.

---

## 6. Réglages

| Rubrique | Ce qu'on y règle |
| --- | --- |
| Grades | Nom, couleur, ordre (glisser-déposer), pôle, niveau de plafond, rémunération (fixe ou variable : quota, base, taux), « soumis au créneau ». Supprimer un grade demande vers quel grade basculer ses employés. |
| Pôles | Regroupent les grades, donnent des permissions par défaut, répartissent les salaires direction / salariés. |
| Niveaux de plafond | Une colonne par niveau dans le tableau des paliers. Le tableau « Niveau de chaque grade » range chaque grade dans un niveau. |
| Grades externes | Staff du serveur, développeur : hors effectif, compta et heures. |
| Permissions | Pages × actions, avec une portée : rien, soi-même, son pôle, tout. |
| Créneaux et quotas | Créneaux proposés, quota journalier (1 h 30), malus pour quota raté (désactivé par défaut). |
| Départs | Salaire de la semaine versé ou non, par défaut, selon le motif. |
| Apparence | Logos du site : un pour le jour et un pour la nuit, ou un seul pour les deux (liens d'images, comme pour le permis). |
| Garage et pointeuse | Zones et stands (avec photo), délai de pause, fréquence radio. Un stand se crée aussi depuis la page Garage. |
| Mon personnage | Super-administrateur seulement : lier son compte à une fiche du Benny's (par exemple importée de Notion) ou se créer un personnage. S'il quitte l'entreprise, il garde son accès de super-administrateur. |
| Avertissements | Types et malus, délai avant inactif, seuil de licenciement proposé. |
| Journal d'activité | Tout ce qui a été fait, avec le bouton **Annuler**. |
| Import Notion | Reprise de la table des employés (voir ci-dessous). |
| Données de test | Fausses données pour essayer le site. |
| Corbeille | Tout ce qui a été supprimé, à restaurer. |

### Import Notion

À faire **une seule fois**, au démarrage du site.

1. Dans Notion, sur la table des employés : menu **⋯ → Exporter**, format **Markdown & CSV**. Ouvre le `.zip` téléchargé et garde le fichier `.csv` (s'il y en a deux, celui qui ne finit **pas** par `_all`).
2. **Réglages → Import Notion → Lire le fichier.** Rien n'est encore importé.
3. Vérifie l'**aperçu** :
   - **Colonnes reconnues** : chaque information du site est associée à une colonne du fichier. Corrige si besoin.
   - **Grades** : chaque grade Notion est associé à un grade du site (« Expérimenté » → Mécano Expert, « Stagiaire » → Recrue). « Ne pas importer » laisse ces lignes de côté.
   - **Lignes** : en rouge, ce qui ne peut pas être importé (nom vide, grade non associé, déjà sur le site, doublon). En orange, des remarques qui n'empêchent pas l'import : un lien de permis stocké dans Notion (il expire) ou un téléphone illisible sont laissés vides, et l'employé les complétera. Les personnes marquées « parties » dans Notion sont décochées.
4. **Importer.** Les employés sont créés **actifs**, avec leur grade et leur date d'arrivée de Notion, mais **sans compte Discord**. Ils apparaissent dans l'effectif, la compta et le tableau des heures.
5. **Rattachement** : à sa première connexion, chaque employé dépose son dossier (avec son UUID). Le gradé qui le traite clique sur **Rattacher à cette fiche** (voir « Traiter une inscription »). La page Import Notion liste les employés pas encore rattachés.

Un import raté s'annule depuis le **journal** : les fiches importées partent à la corbeille (sauf celles déjà rattachées).

### Données de test

Pour essayer le site sans risque : **Charger les données de test** crée des faux employés de tous les grades (avec de faux comptes Discord), plusieurs semaines de pointages, des pauses, des contrats payés et impayés, des dépenses, des avertissements et des départs. Si la compta n'est pas démarrée, elle démarre trois semaines en arrière, avec trois semaines clôturées.

**Supprimer les données de test** efface tout ce jeu d'un clic, y compris ce qui a été ajouté ensuite sur ces fausses données (un avertissement posé sur un faux employé, par exemple). Les vraies données ne sont pas touchées. **À faire avant de passer en production.**

---

## 7. Erreurs fréquentes et comment les annuler

Trois outils :

- **« Action faite · Annuler »** : le message qui suit une petite action : au Garage (pointage, déplacement), en Compta (CA, solde réel, primes et bonus, contrat ou dépense coché payé, dépense ajoutée, modifiée ou supprimée), dans les Heures (correction de pointage, absence) et sur les fiches (avertissement, félicitation, modification). L'auteur peut l'annuler pendant 10 minutes, même sans accès au journal.
- **Journal d'activité** (Réglages) : chaque ligne indique qui, quand, la valeur avant et après. Ouvre la ligne, puis **Annuler cette action**. Le site montre **ce qui va changer** avant d'appliquer. S'il refuse, il dit pourquoi et quoi faire.
- **Corbeille** (Réglages) : employés, contrats, dépenses, pointages, avertissements, paliers, grades… se restaurent d'un clic.

| Erreur | Comment la réparer |
| --- | --- |
| J'ai oublié de pointer | Un gradé ajoute le pointage (Garage ou tableau des heures, motif obligatoire). |
| Mon service s'est coupé pendant une pause trop longue | Un gradé corrige l'heure de fin dans le tableau des heures. |
| Pointage en double ou faux | Clic sur la case du jour → **Corriger**, ou **Mettre ce pointage à la corbeille**. |
| Mauvais grade attribué | Fiche → **Changer de grade**, ou journal → Annuler. |
| Départ déclaré par erreur | Fiche → **Annuler le départ**. |
| Avertissement en trop | **Annuler** dans le message, sinon fiche → Discipline → corbeille, ou journal. |
| Contrat ou dépense coché « payé » par erreur | Décoche la case (semaine non clôturée), ou journal → Annuler. |
| Contrat ou dépense supprimé | Corbeille → **Restaurer**. |
| Semaine coupée trop tôt | **Modifier l'heure de coupure**, ou **Annuler la coupure**. |
| Semaine clôturée avec une erreur | **Rouvrir la semaine** (la plus récente d'abord), corriger, puis vérifier et clôturer de nouveau. |
| Paliers modifiés par erreur | Journal → Annuler, ou corbeille pour une ligne supprimée. Les semaines clôturées ne bougent pas. |
| Dossier rattaché à la mauvaise fiche importée | Journal → ligne « Dossier rattaché… » → Annuler : le dossier repasse en attente. |
| Import Notion raté | Journal → ligne « Import Notion » → Annuler, puis refaire l'import. |
| Données de test oubliées en production | Réglages → Données de test → **Supprimer les données de test**. |

Quelques actions ne s'annulent pas depuis le journal, car elles ont leur propre bouton : le site l'indique et dit où le faire (par exemple, un dossier d'inscription déposé se **refuse** depuis la page Équipe).
