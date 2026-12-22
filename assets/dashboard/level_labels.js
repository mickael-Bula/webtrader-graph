// Badges des niveaux de la stratégie (« Achat R1 », « Cible R2 », « PRU »…), dessinés à gauche du panneau des prix
// (primitive de lightweight-charts). La bibliothèque place le titre d'une ligne de prix à droite, contre l'échelle,
// où il recouvre les dernières bougies. Chaque badge reste centré sur la hauteur de son niveau : s'il en rencontre un
// autre, ou la légende du graphique, il est décalé vers la droite.

// Dimensions en pixels CSS, proches de celles des étiquettes de l'échelle des prix
const LABEL_HEIGHT = 17;
const LABEL_PADDING = 5;
const LABEL_RADIUS = 2;
const LABEL_GAP = 4;
const LEFT_MARGIN = 4;
const LABEL_FONT = "11px 'Inter', sans-serif";
const LABEL_TEXT_COLOR = '#FFFFFF';

/**
 * Place les badges { y, width, ... } dans le panneau { width, height } et ajoute à chacun son abscisse x (bord gauche).
 * Un badge dont le niveau est hors du panneau est retiré. obstacle : zone { right, bottom } occupée en haut à gauche
 * par la légende, ou null. Sur un panneau trop étroit, un badge s'arrête au bord droit, quitte à en recouvrir un autre.
 */
export function layoutLabels(labels, pane, obstacle = null) {
    const placed = [];
    const visible = labels
        .filter(({ y }) => y !== null && y >= 0 && y <= pane.height)
        .sort((a, b) => a.y - b.y);

    for (const label of visible) {
        const behindObstacle = obstacle !== null && label.y - LABEL_HEIGHT / 2 < obstacle.bottom;
        let x = behindObstacle ? Math.max(LEFT_MARGIN, obstacle.right + LABEL_GAP) : LEFT_MARGIN;

        // Les voisins sont parcourus de gauche à droite : un décalage ne peut pas ramener sur un voisin déjà passé
        const neighbours = placed
            .filter((other) => Math.abs(other.y - label.y) < LABEL_HEIGHT)
            .sort((a, b) => a.x - b.x);
        for (const other of neighbours) {
            if (x < other.x + other.width + LABEL_GAP && other.x < x + label.width + LABEL_GAP) {
                x = other.x + other.width + LABEL_GAP;
            }
        }

        const lastX = Math.max(LEFT_MARGIN, pane.width - label.width - LEFT_MARGIN);
        placed.push({ ...label, x: Math.min(x, lastX) });
    }

    return placed;
}

/**
 * Primitive qui dessine les badges des niveaux de l'actif affiché.
 * toY(price) donne l'ordonnée d'un prix à l'écran, ou null s'il ne peut pas être placé.
 * getObstacle() donne la zone { right, bottom } occupée par la légende dans le panneau, ou null.
 */
export class LevelLabelsPrimitive {
    constructor(toY, getObstacle = () => null) {
        this.toY = toY;
        this.getObstacle = getObstacle;
        this.levels = [];
        this.requestUpdate = null;
        // Positions calculées à la dernière mise à jour, lues par le rendu
        this.labels = [];
        this.obstacle = null;
        this.view = {
            // Au-dessus des bougies et des courbes
            zOrder: () => 'top',
            renderer: () => ({ draw: (target) => this.draw(target) }),
        };
    }

    attached({ requestUpdate }) {
        this.requestUpdate = requestUpdate;
    }

    detached() {
        this.requestUpdate = null;
    }

    /**
     * Remplace les niveaux affichés : liste de { price, title, color }
     */
    setLevels(levels) {
        this.levels = levels;
        this.requestUpdate?.();
    }

    updateAllViews() {
        this.labels = this.levels.map(({ price, title, color }) => ({ title, color, y: this.toY(price) }));
        this.obstacle = this.getObstacle();
    }

    paneViews() {
        return [this.view];
    }

    draw(target) {
        target.useMediaCoordinateSpace(({ context, mediaSize }) => {
            context.save();
            context.font = LABEL_FONT;
            context.textAlign = 'left';
            context.textBaseline = 'middle';

            // La largeur d'un texte ne se mesure qu'avec le canevas : le placement se fait donc au moment du dessin
            const labels = this.labels.map((label) => ({
                ...label,
                width: Math.ceil(context.measureText(label.title).width) + 2 * LABEL_PADDING,
            }));

            for (const { x, y, width, title, color } of layoutLabels(labels, mediaSize, this.obstacle)) {
                context.fillStyle = color;
                context.beginPath();
                context.roundRect(x, y - LABEL_HEIGHT / 2, width, LABEL_HEIGHT, LABEL_RADIUS);
                context.fill();

                context.fillStyle = LABEL_TEXT_COLOR;
                context.fillText(title, x + LABEL_PADDING, y);
            }

            context.restore();
        });
    }
}
