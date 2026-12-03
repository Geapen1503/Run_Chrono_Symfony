/**
 * Script unifié pour les écrans d'inscription sur place (/rc/inscriptions/solo, /duo, /trio).
 * Gère le lookup dossard AJAX, la détection de course, le calcul live de catégorie FFA
 * (individuelle ou collective H/F/X) et le filtrage rapide des participants.
 */
document.addEventListener('DOMContentLoaded', function () {
    const workspace = document.getElementById('inscriptionWorkspace');
    if (!workspace) {
        return;
    }

    const mode = workspace.dataset.mode || 'solo';
    const lookupUrl = workspace.dataset.lookupUrl || '';
    const reglesActives = workspace.dataset.reglesActives === 'true';
    const labelAjout = workspace.dataset.labelAjout || 'Enregistrer';
    const labelModif = workspace.dataset.labelModif || 'Mettre à jour';

    const inputDossard = document.getElementById(workspace.dataset.dossardId || '');
    const blocDistanceManuelle = document.getElementById('blocDistanceManuelle');
    const courseInfo = document.getElementById('courseDetecteeInfo');
    const alerteEcrasement = document.getElementById('alerteEcrasement');
    const alerteEcrasementNom = document.getElementById('alerteEcrasementNom');
    const btnChargerDepuisAlerte = document.getElementById('btnChargerDepuisAlerte');
    const etatModeBadge = document.getElementById('etatModeBadge');
    const btnSoumettreLabel = document.getElementById('btnSoumettreLabel');
    const previewCategorie = document.getElementById('previewCategorieFfa');

    let dernierLookup = null;
    let lookupTimer = null;

    const PALIERS_FFA = [
        [85, 'M10'], [80, 'M9'], [75, 'M8'], [70, 'M7'], [65, 'M6'],
        [60, 'M5'], [55, 'M4'], [50, 'M3'], [45, 'M2'], [40, 'M1'],
        [35, 'M0'], [23, 'SE'], [20, 'ES'], [18, 'JU'], [16, 'CA'],
        [14, 'MI'], [12, 'BE'], [10, 'PO'], [7, 'EA'],
    ];

    function calculerCodeFfa(annee) {
        const now = new Date();
        const yearNow = now.getFullYear();
        const saison = now > new Date(yearNow, 8, 1) ? yearNow + 1 : yearNow;
        const age = saison - annee;
        const match = PALIERS_FFA.find(([ageMin]) => age >= ageMin);

        return match ? match[1] : 'BB';
    }

    function calculerCategoriePreview() {
        if (!previewCategorie) {
            return;
        }

        if (mode === 'solo') {
            const selectAnnee = document.getElementById(workspace.dataset.anneeId || '');
            const selectSexe = document.getElementById(workspace.dataset.sexeId || '');
            if (!selectAnnee || !selectSexe) {
                return;
            }
            const annee = parseInt(selectAnnee.value, 10);
            const sexe = selectSexe.value;
            if (!annee || !sexe) {
                previewCategorie.textContent = '—';
                return;
            }
            previewCategorie.textContent = calculerCodeFfa(annee) + '-' + sexe;
            return;
        }

        // Mode équipe (DUO ou TRIO) : année moyenne arrondie au supérieur + sexe H / F / X
        const blocs = workspace.querySelectorAll('.js-membre-bloc');
        const annees = [];
        const sexes = [];

        blocs.forEach(bloc => {
            const selectAnnee = bloc.querySelector('.js-membre-annee');
            const selectSexe = bloc.querySelector('.js-membre-sexe');
            const anneeVal = selectAnnee ? parseInt(selectAnnee.value, 10) : 0;
            const sexeVal = selectSexe ? selectSexe.value : '';
            if (anneeVal > 0) {
                annees.push(anneeVal);
            }
            if (sexeVal === 'H' || sexeVal === 'F') {
                sexes.push(sexeVal);
            }
        });

        if (annees.length !== blocs.length || sexes.length !== blocs.length) {
            previewCategorie.textContent = '—';
            return;
        }

        const anneeMoyenne = Math.ceil(annees.reduce((acc, v) => acc + v, 0) / annees.length);
        const sexesUniques = Array.from(new Set(sexes));
        const sexeCollectif = sexesUniques.length === 1 ? sexesUniques[0] : 'X';

        previewCategorie.textContent = calculerCodeFfa(anneeMoyenne) + '-' + sexeCollectif + ' (moy. ' + anneeMoyenne + ')';
    }

    function mettreAJourEtatDossard(data) {
        if (courseInfo) {
            if (data.course_resolue) {
                courseInfo.innerHTML = 'Course détectée : <span class="badge bg-primary-subtle text-primary"></span>';
                courseInfo.querySelector('span').textContent = data.course_resolue;
                if (blocDistanceManuelle && reglesActives) {
                    blocDistanceManuelle.classList.add('d-none');
                }
            } else if (data.hors_plage) {
                courseInfo.innerHTML = '<span class="text-danger">Hors plage codée (<code>COURSE_NON_CODE</code>)</span>';
                if (blocDistanceManuelle) {
                    blocDistanceManuelle.classList.remove('d-none');
                }
            } else if (!reglesActives) {
                courseInfo.textContent = 'Sélectionnez la course ci-dessous (aucune plage codée détectée).';
                if (blocDistanceManuelle) {
                    blocDistanceManuelle.classList.remove('d-none');
                }
            }
        }

        if (data.found && data.coureur) {
            dernierLookup = data;
            if (alerteEcrasement && alerteEcrasementNom) {
                alerteEcrasementNom.textContent = data.coureur.nom_prenom;
                alerteEcrasement.classList.remove('d-none');
            }
            if (etatModeBadge) {
                etatModeBadge.innerHTML = '<span class="badge bg-warning-subtle text-warning fs-12 px-3 py-2"><i class="ri-edit-line me-1"></i>Mode modification — #' + data.coureur.dossard + '</span>';
            }
            if (btnSoumettreLabel) {
                btnSoumettreLabel.textContent = labelModif;
            }
        } else {
            dernierLookup = null;
            if (alerteEcrasement) {
                alerteEcrasement.classList.add('d-none');
            }
            if (etatModeBadge) {
                etatModeBadge.innerHTML = '<span class="badge bg-success-subtle text-success fs-12 px-3 py-2"><i class="ri-add-circle-line me-1"></i>Nouvelle inscription</span>';
            }
            if (btnSoumettreLabel) {
                btnSoumettreLabel.textContent = labelAjout;
            }
        }
    }

    function verifierDossard(val) {
        const num = parseInt(val, 10);
        if (!num || num <= 0) {
            mettreAJourEtatDossard({ found: false, coureur: null, membres: null, course_resolue: null, hors_plage: false });
            if (courseInfo) {
                courseInfo.textContent = 'Saisissez un numéro ou choisissez le prochain libre à droite.';
            }
            return;
        }

        const sep = lookupUrl.includes('?') ? '&' : '?';
        const url = lookupUrl + sep + 'mode=' + encodeURIComponent(mode) + '&dossard=' + encodeURIComponent(num);

        fetch(url, { headers: { 'Accept': 'application/json' } })
            .then(r => (r.ok ? r.json() : null))
            .then(data => {
                if (data) {
                    mettreAJourEtatDossard(data);
                }
            })
            .catch(() => {});
    }

    if (inputDossard) {
        inputDossard.addEventListener('input', function () {
            clearTimeout(lookupTimer);
            lookupTimer = setTimeout(() => verifierDossard(inputDossard.value), 180);
        });
    }

    if (btnChargerDepuisAlerte) {
        btnChargerDepuisAlerte.addEventListener('click', function () {
            if (!dernierLookup || !dernierLookup.coureur) {
                return;
            }
            const c = dernierLookup.coureur;

            if (mode === 'solo') {
                const fNom = document.getElementById(workspace.dataset.nomId || '');
                const fPrenom = document.getElementById(workspace.dataset.prenomId || '');
                const fSexe = document.getElementById(workspace.dataset.sexeId || '');
                const fAnnee = document.getElementById(workspace.dataset.anneeId || '');
                const fClub = document.getElementById(workspace.dataset.clubId || '');
                const fLicence = document.getElementById(workspace.dataset.licenceId || '');

                if (fNom) fNom.value = c.nom || '';
                if (fPrenom) fPrenom.value = c.prenom || '';
                if (fSexe) fSexe.value = c.sexe || '';
                if (fAnnee) fAnnee.value = c.annee ? String(c.annee) : '';
                if (fClub) fClub.value = c.club || '';
                if (fLicence) fLicence.value = c.licence || '';
            } else {
                const fNomEquipe = document.getElementById(workspace.dataset.nomEquipeId || '');
                if (fNomEquipe) {
                    fNomEquipe.value = c.club || '';
                }

                const membres = Array.isArray(dernierLookup.membres) ? dernierLookup.membres : [];
                const blocs = workspace.querySelectorAll('.js-membre-bloc');
                blocs.forEach((bloc, idx) => {
                    const m = membres[idx];
                    if (!m) {
                        return;
                    }
                    const fNom = bloc.querySelector('.js-membre-nom');
                    const fPrenom = bloc.querySelector('.js-membre-prenom');
                    const fSexe = bloc.querySelector('.js-membre-sexe');
                    const fAnnee = bloc.querySelector('.js-membre-annee');

                    if (fNom) fNom.value = m.nom || '';
                    if (fPrenom) fPrenom.value = m.prenom || '';
                    if (fSexe) fSexe.value = m.sexe || '';
                    if (fAnnee) fAnnee.value = m.annee ? String(m.annee) : '';
                });
            }

            calculerCategoriePreview();
        });
    }

    document.querySelectorAll('.js-pick-dossard').forEach(btn => {
        btn.addEventListener('click', function () {
            if (!inputDossard) {
                return;
            }
            inputDossard.value = btn.dataset.dossard || '';
            inputDossard.focus();
            verifierDossard(inputDossard.value);
        });
    });

    if (mode === 'solo') {
        const selectSexe = document.getElementById(workspace.dataset.sexeId || '');
        const selectAnnee = document.getElementById(workspace.dataset.anneeId || '');
        if (selectSexe) selectSexe.addEventListener('change', calculerCategoriePreview);
        if (selectAnnee) selectAnnee.addEventListener('change', calculerCategoriePreview);
    } else {
        workspace.querySelectorAll('.js-membre-sexe, .js-membre-annee').forEach(el => {
            el.addEventListener('change', calculerCategoriePreview);
        });
    }
    calculerCategoriePreview();

    const filtreRapide = document.getElementById('filtreParticipantsRapides');
    const tableRapide = document.getElementById('tableParticipantsRapides');
    if (filtreRapide && tableRapide) {
        filtreRapide.addEventListener('input', function () {
            const q = filtreRapide.value.toLowerCase().trim();
            tableRapide.querySelectorAll('tbody tr[data-search]').forEach(row => {
                row.style.display = (row.dataset.search || '').includes(q) ? '' : 'none';
            });
        });
    }
});
