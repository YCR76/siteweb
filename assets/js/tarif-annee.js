(() => {
  const annee = document.body.dataset.tarifAnnee;
  if (!annee) return;

  const noteTexte = ` (tarifs ${annee})`;
  const selecteur = '.tarif:not([data-ref="application-tarif"])';

  document.querySelectorAll(".page-body").forEach((racine) => {
    const blocs = new Set();
    racine.querySelectorAll(selecteur).forEach((tarif) => {
      const bloc = tarif.closest("p, li, h1, h2, h3, h4, h5, h6, dd, dt");
      if (!bloc || bloc.closest("table")) return;
      if (bloc.querySelector('[data-ref="application-tarif"]')) return;
      blocs.add(bloc);
    });

    blocs.forEach((bloc) => {
      const dejaTraites = new Set();
      let noteAjoutee = false;

      bloc.querySelectorAll(selecteur).forEach((tarif) => {
        if (tarif.closest("table")) return;
        const walker = document.createTreeWalker(bloc, NodeFilter.SHOW_TEXT);
        walker.currentNode = tarif;
        let noeud = walker.nextNode();
        while (noeud && tarif.contains(noeud)) noeud = walker.nextNode();

        let trouve = false;
        while (noeud) {
          const m = noeud.textContent.match(/[.!?](?=\s|$)/);
          if (m) {
            trouve = true;
            if (!dejaTraites.has(noeud)) {
              dejaTraites.add(noeud);
              const reste = noeud.splitText(m.index + 1);
              const note = document.createElement("span");
              note.className = "tarif-annee";
              note.textContent = noteTexte;
              noeud.parentNode.insertBefore(note, reste);
              noteAjoutee = true;
            }
            break;
          }
          noeud = walker.nextNode();
        }

        if (!trouve && !noteAjoutee) {
          const note = document.createElement("span");
          note.className = "tarif-annee";
          note.textContent = noteTexte;
          bloc.appendChild(note);
          noteAjoutee = true;
        }
      });
    });
  });
})();
