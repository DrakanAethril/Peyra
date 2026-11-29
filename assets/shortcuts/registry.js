/*
 * The central registry of keyboard shortcuts (design-ux.md § 5). One canonical name per combination
 * ("Ctrl+Enter", "Alt+1", "F10", "?"), the same name the server writes in data-px-shortcut and that
 * App\Twig\Shortcut turns into a French key label. Global shortcuts are listed here; a screen adds
 * its own by marking the element that answers them: <button data-px-shortcut="F10">.
 */

// On macOS, Cmd stands for Ctrl on these letters only (design-ux.md § 5.1).
const MAC_COMMAND_LETTERS = new Set(['K', 'S', 'B', 'Z', 'A', 'D']);

// The browser's own keys Peyra never takes (design-ux.md § 5.1).
const NEVER = new Set(['F11', 'F12', 'Ctrl+N', 'Ctrl+T', 'Ctrl+W', 'Alt+ArrowLeft', 'Alt+ArrowRight', 'Alt+D', 'F3']);

const KEY_NAMES = {
    ' ': 'Space',
    Esc: 'Escape',
    Del: 'Delete',
    Left: 'ArrowLeft',
    Right: 'ArrowRight',
    Up: 'ArrowUp',
    Down: 'ArrowDown',
};

/**
 * Shortcuts every screen answers, in the order the shortcut sheet lists them. `when` is a selector
 * the page must hold for the shortcut to mean something there (the search Ctrl K opens, a bar of
 * module tabs): the sheet never lists a key that would do nothing.
 */
export const GLOBAL_SHORTCUTS = [
    { combo: 'Ctrl+K', label: 'Recherche globale', when: '[data-px-shortcut~="Ctrl+K"]' },
    { combo: 'Alt+1', label: 'Entrées du menu, dans l’ordre (Alt 1 à Alt 0)' },
    { combo: 'Ctrl+B', label: 'Replier ou déplier le menu' },
    { combo: 'Ctrl+Alt+ArrowLeft', label: 'Onglet précédent du module', when: '.px-moduletabs a' },
    { combo: 'Ctrl+Alt+ArrowRight', label: 'Onglet suivant du module', when: '.px-moduletabs a' },
    { combo: '?', label: 'Raccourcis de cet écran (aussi F1)' },
    { combo: 'Escape', label: 'Fermer le panneau ouvert' },
    { combo: 'F10', label: 'Enregistrer (aussi Ctrl S)' },
    { combo: 'Ctrl+Enter', label: 'Valider, exécuter, déposer' },
];

/**
 * The keys of the entry grid and of the payslip grid, which answer inside them only (the grid's
 * keydown handler, assets/controllers/entry_grid_controller.js and payslip_controller.js). They are
 * not bound from here: this list is what the student's aide-mémoire prints, so a key the grids answer
 * is named once, in words, and StudentMemoPageTest fails when the page does not carry it.
 */
export const GRID_SHORTCUTS = [
    { combo: 'Tab', label: 'Champ suivant de la ligne (Maj Tab : le précédent)' },
    { combo: 'Enter', label: 'Valider la cellule et aller au champ à remplir' },
    { combo: 'F4', label: 'Chercher un compte ou un tiers (dans la cellule du compte)' },
    { combo: 'Alt+Insert', label: 'Créer le compte ou le tiers qui manque' },
    { combo: 'F5', label: 'Détail du compte de la ligne, ou du calcul d’une rubrique du bulletin' },
    { combo: 'F6', label: 'Choisir un modèle d’écriture' },
    { combo: 'Ctrl+F6', label: 'Sortir de la grille (Tab y reste)' },
    { combo: '+', label: 'Équilibrer : la ligne prend le montant qui manque (cellule débit ou crédit)' },
    { combo: 'Ctrl+D', label: 'Recopier la cellule de la ligne du dessus' },
    { combo: 'Insert', label: 'Ajouter une ligne (une rubrique, dans le bulletin)' },
    { combo: 'Ctrl+Delete', label: 'Retirer la ligne (la rubrique, dans le bulletin)' },
    { combo: 'Ctrl+ArrowUp', label: 'Écriture précédente (salarié précédent, dans le bulletin)' },
    { combo: 'Ctrl+ArrowDown', label: 'Écriture suivante (salarié suivant, dans le bulletin)' },
    { combo: 'Escape', label: 'Abandonner la saisie de la cellule ou de la ligne' },
];

/** Aliases: a combination that triggers another one's element. */
export const ALIASES = { 'Ctrl+S': 'F10', F1: '?' };

/** Combinations that only count outside a text field (a typed character must stay a character). */
export const OUTSIDE_FIELDS = new Set(['?', '/', 'N', '1', '2', '3', '4']);

/** The canonical name of a keydown event, or null for a key alone that names nothing. */
export function comboOf(event) {
    let key = KEY_NAMES[event.key] ?? event.key;
    if (['Control', 'Shift', 'Alt', 'Meta', 'AltGraph'].includes(key)) {
        return null;
    }
    // With Alt (and on macOS Option), event.key is a composed character: read the physical key.
    if (event.altKey && /^Digit[0-9]$/.test(event.code)) {
        key = event.code.slice(5);
    } else if (event.altKey && /^Key[A-Z]$/.test(event.code)) {
        key = event.code.slice(3);
    }
    if (key.length === 1) {
        key = key.toUpperCase();
    }

    const letterIsCommand = event.metaKey && MAC_COMMAND_LETTERS.has(key);
    const parts = [];
    if (event.ctrlKey || letterIsCommand || (event.metaKey && key === 'Enter')) {
        parts.push('Ctrl');
    }
    if (event.altKey) {
        parts.push('Alt');
    }
    // Shift is part of the name only for keys whose character it does not already change.
    if (event.shiftKey && key.length > 1) {
        parts.push('Shift');
    }
    parts.push(key);

    return parts.join('+');
}

export function isNever(combo) {
    return NEVER.has(combo);
}

export function isTextField(element) {
    if (!(element instanceof HTMLElement)) {
        return false;
    }
    if (element.isContentEditable) {
        return true;
    }
    if (element instanceof HTMLTextAreaElement || element instanceof HTMLSelectElement) {
        return true;
    }
    if (element instanceof HTMLInputElement) {
        return !['checkbox', 'radio', 'button', 'submit', 'reset', 'range', 'color', 'file'].includes(element.type);
    }

    return false;
}

/** French label of a combination, as on screen: "Ctrl ↵", "Échap", "Alt 1". Mirrors App\Twig\Shortcut. */
export function labelOf(combo) {
    const names = {
        Ctrl: 'Ctrl',
        Alt: 'Alt',
        Shift: 'Maj',
        Enter: '↵',
        Escape: 'Échap',
        Space: 'Espace',
        Delete: 'Suppr',
        Insert: 'Inser',
        Tab: 'Tab',
        ArrowUp: '↑',
        ArrowDown: '↓',
        ArrowLeft: '←',
        ArrowRight: '→',
        PageUp: 'Page préc.',
        PageDown: 'Page suiv.',
        Home: 'Début',
        End: 'Fin',
    };
    const parts = combo.split('+');
    if (parts.length === 1 && parts[0] === 'Enter') {
        return 'Entrée';
    }

    return parts.map((part) => names[part] ?? part).join(' ');
}
