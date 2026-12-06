# SymSvel Google Login

<!-- symsvel-brand:start -->
<p align="center">
  <a href="https://symsvel.com/"><img src="https://raw.githubusercontent.com/Symsvel-Framework/symsvel-tooling/07264829c404bcaecf1d8ce25c6a71e5beab2ae9/resources/documentation/theme/mark.png" alt="SymSvel Framework" width="48"></a>
  &nbsp;&nbsp;
  <a href="https://doc.symsvel.com/"><img src="https://raw.githubusercontent.com/Symsvel-Framework/symsvel-tooling/07264829c404bcaecf1d8ce25c6a71e5beab2ae9/resources/documentation/theme/zeko.webp" alt="Zeko, le gecko SymSvel" width="88"></a>
</p>
<p align="center"><a href="https://symsvel.com/">Site officiel</a> · <a href="https://doc.symsvel.com/">Documentation développeur</a></p>
<!-- symsvel-brand:end -->

> [!IMPORTANT]
> **Vous souhaitez utiliser SymSvel ? Rendez-vous sur [SymSvel CLI](https://github.com/Symsvel-Framework/symsvel-cli).** Ce dépôt est un **composant du framework**, pas un point d'installation autonome. Création de projets, installation des modules et mises à jour passent par la CLI. Les éventuelles commandes Composer, npm ou Symfony décrites ci-dessous concernent le travail des mainteneurs, sauf indication explicite contraire.

> [!WARNING]
> **SymSvel est en cours de développement.** Les fonctionnalités et procédures peuvent évoluer ou présenter des anomalies. **Utilisation à vos risques et périls.**

Module facultatif, en cours de développement, destiné à la **connexion Google côté App**. Le parcours est implémenté sur une branche de qualification et reste non publié. Les crash-tests locaux et la validation finale sont indispensables avant utilisation en production.

---

## Intégration continue GitHub-hosted (22/11/2026)

La QA active de ce dépôt public (`.github/workflows/qa.yml`) utilise **GitHub-hosted Ubuntu 24.04** (`ubuntu-latest`), et non les runners Docker du mainteneur. Le workflow utilisait déjà GitHub-hosted ; il reste sur Ubuntu avec PHP 8.4 et ses tests Composer.

Les runners locaux sont réservés aux dépôts privés `symsvel-packages` et `symsvel-recipes`. Les crash-tests restent distincts de la CI.

## Licence MIT et contributions

Ce dépôt est distribué sous [licence MIT](LICENSE). Le code peut être utilisé, modifié et redistribué, y compris dans des projets commerciaux ou propriétaires, dans les conditions de cette licence (notamment la conservation de la notice de copyright et de licence).

**Contribuer :** créer un fork, puis proposer une pull request vers `dev` lorsque cette branche existe, sinon vers la branche par défaut. Expliquer la modification et fournir les tests et la documentation concernés. Les mainteneurs conservent la maîtrise des revues, des validations (CI et crash-tests), de l'intégration et des releases officielles. Une PR ne garantit pas son acceptation.

**Versions officielles :** seules les versions diffusées par l'organisation [Symsvel-Framework](https://github.com/Symsvel-Framework) sont officielles. Les forks sont libres sous MIT, mais ne doivent pas être présentés comme officiellement approuvés par les mainteneurs. Cette distinction n'ajoute aucune restriction aux droits accordés par la licence MIT sur le code.

## Participer et soutenir le projet

SymSvel est un projet en cours de développement. Pour contribuer, proposer une amélioration ou échanger avec le mainteneur : **[xavier@xavier-tezza.fr](mailto:xavier@xavier-tezza.fr)**.

SymSvel vous est utile et vous souhaitez me remercier ? **Offrez-moi une bière ! 🍺** (lien PayPal à compléter avant l'ouverture publique).

## Promotion stable décembre 2026 / December 2026 stable promotion

FR : les contraintes Composer stables minimales de cette promotion sont : `module-settings: ^1.0.3`, `module-auth: ^1.2`, `module-users: ^1.2`, `module-two-factor: ^1.0.3`, `module-gdpr: ^1.0`, `tooling: ^1.5`, `module-mails: ^1.1`, `module-documents: ^1.0`. Aucun contournement de stabilité : la CI doit résoudre les tags réels avant merge. Le canal dev est inchangé.

EN: the minimum stable Composer constraints for this promotion are listed above. CI must resolve actual tags before merge; no stability bypass. The development channel is unchanged.
