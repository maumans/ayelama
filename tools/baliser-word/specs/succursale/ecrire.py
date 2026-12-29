import json,os
ICI=os.path.dirname(os.path.abspath(__file__))
A='mere_associes_physiques.'; M='mere_associes_morales.'
entete=[
 {"p":"OURA GROUP","r":[["OURA GROUP","${mere.denomination}"]]},
 {"p":"SOCIÉTÉ ANONYME UNIPERSONNELLE","r":[["SOCIÉTÉ ANONYME UNIPERSONNELLE","${mere.forme_capitales}"]]},
 {"p":"CAPITAL SOCIAL","r":[["144.100.821 DE FRANCS CFA","${mere.capital_en_tete}"]]},
 {"p":"RCCM/MA-BKO","r":[["RCCM/MA-BKO/2019.B.7956","${mere.rccm}"]]},
]
def rep(n,): return [
 {"p":"Monsieur Mamadou Lamine","n":n,"r":[["Monsieur Mamadou Lamine NIARE demeurant à Conakry (Guinée), quartier Nongo Tady, Commune de Ratoma","${ger.civilite_longue} ${ger.prenom_nom} ${ger.domicile_comparution}"]]},
 {"p":"Né à Conakry","n":n,"r":[["Né à Conakry (Guinée), le vingt-sept Août mille neuf-cent soixante-un","${ger.ne} à ${ger.ne_a}, le ${ger.date_naissance_texte}"]]},
 {"p":"De nationalité Guinéenne","n":n,"r":[["Guinéenne, titulaire de la Carte d'identité CEDEAO numéro 2127082390000374, délivrée le trente-un Octobre deux mille vingt-quatre à Conakry, et expirant le trente-un Octobre deux mille vingt-neuf",
   "${ger.nationalite}, titulaire ${ger.piece_titre} numéro ${ger.piece_numero}, délivré${ger.piece_accord} le ${ger.piece_delivree_le_texte} à ${ger.piece_delivree_a}, et expirant le ${ger.piece_expire_le_texte}"]]},
]
S={}
S['pv']=entete+[
 {"p":"SIÈGE SOCIAL","r":[["BAMAKO, QUARTIER HAMDALLAYE ACI 2000, AVENUE DU MALI.","${mere.siege} (${mere.pays})."]]},
 {"p":"PROCES-VERBALDES","r":[["PROCES-VERBALDES DECISIONS","PROCES-VERBAL DES ${pv.decisions_capitales}"]]},
 {"p":"DE L'ACTIONNAIRE UNIQUE","r":[["DE L'ACTIONNAIRE UNIQUE","${pv.de_auteur_capitales}"]]},
 {"p":"L'AN DEUX","r":[["DEUX MILLE VINGT-CINQ","${pv.annee_capitales}"]]},
 {"p":"LE …","r":[["…….JUIN","${pv.jour_capitales}"]]},
 {"p":"A DOUZE","r":[["DOUZE HEURES","${pv.heure_capitales}"]]},
 {"p":"Monsieur Mahamadou","copie_apres":"De nationalité Malienne","bloc":"mere_associes_morales","r":[
   ["Monsieur Mahamadou dit Kafougouna SAMAKE, Ingénieur financier, demeurant à Bamako, quartier Samaya Cité BMS villa N°8",
    "La société ${%snom}, ${%sforme}, ayant son siège social ${%ssiege_redige}, immatriculée au ${%sregistre_texte} sous le numéro ${%srccm}, représentée par ${%srepresentant}"%((M,)*6)]]},
 {"p":"Monsieur Mahamadou","r":[["Monsieur Mahamadou dit Kafougouna SAMAKE, Ingénieur financier, demeurant à Bamako, quartier Samaya Cité BMS villa N°8",
    "${%scivilite_longue} ${%sprenom_nom}${%sprofession_mention}, ${%sdomicile_comparution}"%((A,)*4)]]},
 {"p":"Né à Bamako","r":[["Né à Bamako (Mali), le seize Juin  mille neuf cent quatre-vingt-deux","${%sne} à ${%sne_a}, le ${%sdate_naissance_texte}"%((A,)*3)]]},
 {"p":"De nationalité Malienne","r":[["Malienne, titulaire du passeport numéro AA0567160, délivré le neuf Juin deux mille vingt-un par la DPF de Bamako, et expirant le neuf Juin deux mille vingt-un",
    "${%snationalite}, titulaire ${%spiece_titre} numéro ${%spiece_numero}, délivré${%spiece_accord} le ${%spiece_delivree_le_texte} à ${%spiece_delivree_a}, et expirant le ${%spiece_expire_le_texte}"%((A,)*7)]]},
 {"p":"Monsieur Mahamadou","jusqua":"De nationalité Malienne","bloc":"mere_associes_physiques"},
 {"p":"Actionnaire Unique de","r":[["Actionnaire Unique de","${pv.auteur} de"],["OURA GROUP SAU, Société à Anonyme Unipersonnelle,","${mere.nom_complet}, ${mere.forme_redigee},"],
    ["BAMAKO, quartier Hamdallaye ACI 2000, Avenue Du Mali,","${mere.siege_redige},"],["RCCM/MA-BKO/2019.B.7956","${mere.rccm}"],["a pris les décisions","${pv.a_pris} les ${pv.decisions}"]]},
 {"p":"PREMIERE DECISION","r":[["DECISION","${pv.decision_capitales}"]]},
 {"p":"L'actionnaire unique décide d'ouvrir","r":[["L'actionnaire unique décide","${pv.auteur_sujet} ${pv.decide}"]]},
 {"p":"-Dénomination","r":[["OURA GROUP GUINEE","${soc.denomination}"]]},
 {"p":"-Siège Sociale","r":[["Sociale","Social"],["fixé provisoirement à l'étude de Maître Ayelama BAH, Notaire, titulaire de la charge n° 21, avec résidence à Ratoma, (R. Guinée), Nongo, 3ème Etage, Immeuble Vista Bank, Commune de Ratoma","${soc.siege_succursale}"]]},
 {"p":"Services de logistique","r":[["Services de logistique et de transport","${soc.activites.libelle}"]],"bloc":"soc.activites"},
]+[{"p":d,"supprimer":True} for d in ("Activités d'import","Services de négoce","Services de prestation","Services de sécurité","Services de courtage","Services financiers")]+[
 {"p":"DEUXIEME DECISION","r":[["DECISION","${pv.decision_capitales}"]]},
 {"p":"L'actionnaire unique décide nommer","r":[["L'actionnaire unique décide nommer","${pv.auteur_sujet} ${pv.decide} de nommer"],["OURA GROUP SA","${soc.denomination}"]]},
]+rep(1)+[
 {"p":"TROISIEME DECISION","r":[["DECISION","${pv.decision_capitales}"]]},
 {"p":"L'actionnaire unique, donne","r":[["L'actionnaire unique, donne","${pv.auteur_sujet} ${pv.donne}"]]},
 {"p":"De tout ce que","r":[["l'actionnaire Unique","${pv.auteur_minuscule}"]]},
 {"p":"L'actionnaire Unique","r":[["L'actionnaire Unique","${pv.auteur_sujet}"]]},
]
S['depot-actes']=entete+[
 {"p":"SIÈGE SOCIAL","r":[["BAMAKO, QUARTIER HAMDALLAYE ACI 2000, AVENUE DU MALI (REPUBLIQUE DE GUINEE)","${mere.siege} (${mere.pays})"]]},
 {"p":"L'AN DEUX","r":[["DEUX MILLE VINGT-CINQ","${annee_lettres}"]]},
 {"p":"LE TREIZE","r":[["TREIZE JUIN","${date_acte_lettres}"]]},
 {"p":"Maître Ayelama BAH, Notaire","r":[["Maître Ayelama BAH","${office.notaire}"],["Nongo, 3ème Etage, Immeuble FiBANK","${office.adresse}"]]},
 {"p":"A reçu","r":[["DES DECISIONS DE L'ACTIONNAIRE UNIQUE","DES ${pv.decisions_capitales} ${pv.de_auteur_capitales}"],["OURA GROUP SAU","${mere.nom_complet}"]]},
]+rep(1)+[
 {"p":"A ce présent","r":[["présent","présent${ger.accord}"]]},
 {"p":"Agissant","r":[["OURA GROUP","${mere.denomination}"],["Société Anonyme Unipersonnelle","${mere.forme_redigee}"],["144.100.821 FCFA","${mere.capital_redige}"],
   ["Bamako, Quartier Hamdallaye ACI 2000, Avenue du Mali immatriculée","${mere.siege_redige}, immatriculée"],["RCCM/MA-BKO/2019.B.7956","${mere.rccm}"]]},
 {"p":"Ci-après","r":[["dénommé","dénommé${ger.accord}"]]},
 {"p":"Aux termes","r":[["douze Juin deux mille vingt-cinq","${pv.date_texte}"],["des décisions, l'actionnaire unique","des ${pv.decisions}, ${pv.auteur_minuscule}"],["OURA GROUP SAU","${mere.nom_complet}"],["pris a les décisions","${pv.a_pris} les ${pv.decisions}"]]},
 {"p":"▫ Ouvrir","r":[["OURA GROUP SAU,","${mere.nom_complet},"],["sera, à Almamya, Commune de Kaloum, Conakry (République de Guinée), BP.E4106 sous","sera ${soc.siege_succursale}, sous"],["OURA GROUP GUINEE","${soc.denomination}"]]},
 {"p":"▫ Nommer","r":[["Monsieur Monsieur Mamadou Lamine NIARE","${ger.civilite_longue} ${ger.prenom_nom}"],["Réprésentant","Représentant"],["OURA GROUP SAU","${soc.denomination}"]]},
 {"p":"(01) copie","r":[["DES DECISIONS DE L'ACTIONNAIRE UNIQUE EN DATE DU 12 JUIN 2025","DES ${pv.decisions_capitales} ${pv.de_auteur_capitales} EN DATE DU ${pv.date_capitales}"]]},
 {"p":"Ledit acte","r":[["DEUX (02)","${pv.pages_texte}"]]},
 {"p":"Ledit Requérant","r":[["de la personne qui y est nommée","${pv.signataires}"]]},
 {"p":"Tous les frais","r":[["OURA GROUP SAU","${mere.nom_complet}"]]},
 {"p":"DONT ACTE","r":[["TROIS (03)","${acte.nb_pages_lettres} (${acte.nb_pages})"]]},
 {"p":"Maître Ayelama BAH","n":2,"r":[["Maître Ayelama BAH","${office.notaire}"]]},
]
S['insertion']=[
 {"p":"Nongo, Immeuble","r":[["Nongo, Immeuble VistaBank, 3ème étage","${office.adresse}"]]},
 {"p":"OURA GROUP","r":[["OURA GROUP","${mere.denomination}"]]},
 {"p":"Aux termes","r":[["……………….. 2025","${pv.date_texte}"],["portant décisions","portant ${pv.decisions}"],["OURA GROUP","${mere.denomination}"],["Société Anonyme Unipersonnelle","${mere.forme_redigee}"],["144.100.821 FCFA","${mere.capital_redige}"],
   ["Bamako, Quartier Hamdallaye ACI 2000 (République de Guinée)","${mere.siege_redige}"],["RCCM/MA-BKO.2019.7956 EN DATE DU 06/11/2023","${mere.rccm}${mere.rccm_date_mention}"],["L'Actionnaire Unique  a pris les résolutions","${pv.auteur_minuscule} ${pv.a_pris} les ${pv.decisions}"]]},
 {"p":"Ouvrir","r":[["Société OURA GROUP,","Société ${mere.nom_complet},"],["sera, fixé provisoirement à l'étude de Maître Ayelama BAH, Notaire, titulaire de la charge n° 21, avec résidence à Ratoma, (R. Guinée), Nongo, 3ème Etage, Immeuble Vista Bank, Commune de Ratoma  sous","sera ${soc.siege_succursale}, sous"],["OURA GROUP GUINEE SAU","${soc.denomination}"]]},
 {"p":"Nommer","r":[["Monsieur Mahamadou dit Kafougouna SAMAKE","${ger.civilite_longue} ${ger.prenom_nom}"],["Réprésentants legal ","Représentant légal"],["OURA GROUP GUINEE","${soc.denomination}"]]},
 {"p":"REGISTRE DU COMMERCE","r":[["Régistre","Registre"],["TCC.2025.B","TCC.${acte.annee}.B"]]},
]
adr="ALMAMYA, COMMUNE DE KALOUM, CONAKRY (REPUBLIQUE DE GUINEE), BP.E4106"
S['rccm']=[
 {"cases":[3,4,11]},
 {"p":"DENOMINATION","r":[["OURA GROUP GUUINEE","${soc.denomination}"]]},
 {"p":"ADRESSE DU SIEGE","r":[["BAMAKO, QUARTIER HAMDALLAYE ACI 2000, AVENUE DU MALI  (REPUBLIQUE DU MALI)","${mere.siege} (${mere.pays})"]]},
 {"p":"ADRESSE DE L'ETABLISSEMENT","r":[[adr,"${soc.siege_succursale_rccm}"]]},
 {"p":"N° R.C.C.M. DU SIEGE","r":[["RCCM/MA-BKO/2019.B.7956","${mere.rccm}"]]},
 {"p":"ACTIVITES","r":[["Services Logistiques et de Transport ; Activités d'Import-Export et de trading ; Services de négoce de produits pétroliers ; services de prestation en génie civil et bâtiment ; Services de sécurité et de sûreté ; services de courtage en assurances","${soc.objet_social_ligne}"]]},
 {"p":"Date de début","r":[["13 Juin 2025","${soc.date_debut_activite_rccm}"]]},
 {"p":"Adresse : ALMAMYA","r":[[adr,"${soc.siege_succursale_rccm}"]]},
 {"p":"NIARE","r":[["NIARE","${ger.nom_famille}"]]},
 {"p":"Mamadou Lamine","r":[["Mamadou Lamine","${ger.prenoms}"]]},
 {"p":"Né à Conakry","r":[["Né à Conakry (Guinée) le 27 Août 1961","${ger.ne} à ${ger.ne_a}, le ${ger.date_naissance_court}"]]},
 {"p":"Nongo Tady","r":[["Nongo Tady, Commune de Lambanyi Conakry (République de Guinée)","${ger.domicile_rccm}"]]},
 {"p":"LE SOUSSIGNE","r":[["Maître Ayelama BAH","${office.notaire}"]]},
 {"p":"Le …","r":[["……………2025","……………${acte.annee}"]]},
]
S['page-garde']=[
 {"p":"ACTE DE DEPOT","r":[["DES DECISIONS DE L'ACTIONNAIRE UNIQUE","DES ${pv.decisions_capitales} ${pv.de_auteur_capitales}"]]},
 {"p":"DE LA SOCIETE","r":[["OURA GROUP","${mere.denomination}"]]},
]
for k,v in S.items(): json.dump(v,open(os.path.join(ICI,k+'.json'),'w',encoding='utf8'),ensure_ascii=False,indent=1)
