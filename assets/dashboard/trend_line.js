// Dessin des lignes de tendance de l'utilisateur sur la série des bougies (primitive de lightweight-charts).
// La bibliothèque n'a pas d'outil de dessin : la primitive recalcule les positions à chaque mise à jour
// du graphique (déplacement, zoom, redimensionnement) et trace les segments sur le canevas du panneau des prix.
// Une ligne prolongée est tracée jusqu'au bord du panneau, du côté demandé. Chaque ligne a sa couleur et son épaisseur.

import { DEFAULT_DRAWING_COLOR, DEFAULT_DRAWING_WIDTH, drawingColor, drawingWidth, extendSegment, isExtended } from './drawings.js';

// Ligne sélectionnée : sa couleur et son épaisseur ne changent pas (elles restent visibles pendant qu'on les essaie) ;
// une poignée ronde à chaque point signale la sélection (cercle creux sur le fond du graphique)
const HANDLE_RADIUS = 4;
const BACKGROUND_COLOR = '#0B0E14';
// Aperçu entre les deux clics : tirets, et un point plein au départ
const PREVIEW_DASH = [4, 4];
const START_MARKER_RADIUS = 3;

// Identifiant transmis au graphique quand le curseur survole un tracé
const HOVER_ID = 'user-drawing';

/**
 * Primitive qui trace toutes les lignes de tendance de l'actif affiché, et l'aperçu de celle en cours de tracé.
 * toScreen({ time, price }) donne la position { x, y } d'un point à l'écran, ou null s'il ne peut pas être placé.
 * Elle indique aussi au graphique le curseur à afficher au survol d'un tracé, quel qu'il soit (voir hitTest).
 */
export class TrendLinesPrimitive {
    constructor(toScreen) {
        this.toScreen = toScreen;
        this.lines = [];
        this.selectedId = null;
        this.preview = null;
        this.requestUpdate = null;
        this.cursorResolver = null;
        // Positions calculées à la dernière mise à jour, lues par le rendu
        this.segments = [];
        this.previewShape = null;
        this.view = { renderer: () => ({ draw: (target) => this.draw(target) }) };
    }

    attached({ requestUpdate }) {
        this.requestUpdate = requestUpdate;
    }

    detached() {
        this.requestUpdate = null;
    }

    /**
     * Remplace les lignes tracées (lignes de tendance de l'actif affiché) et l'identifiant de la ligne sélectionnée
     */
    setLines(lines, selectedId = null) {
        this.lines = lines;
        this.selectedId = selectedId;
        this.requestUpdate?.();
    }

    /**
     * Fonction qui donne le curseur à afficher en un point { x, y } du panneau des prix (null : curseur du graphique)
     */
    setCursorResolver(resolver) {
        this.cursorResolver = resolver;
    }

    /**
     * Appelée par le graphique au survol : le curseur choisi l'emporte sur celui du graphique.
     * Les supports et résistances passent aussi par ici : leurs lignes de prix ne peuvent pas changer le curseur.
     */
    hitTest(x, y) {
        const cursorStyle = this.cursorResolver?.({ x, y }) ?? null;

        return cursorStyle === null ? null : { cursorStyle, externalId: HOVER_ID, zOrder: 'top' };
    }

    /**
     * Aperçu de la ligne en cours : null, ou { start, end } où end (position du curseur) peut être null
     */
    setPreview(preview) {
        this.preview = preview;
        this.requestUpdate?.();
    }

    updateAllViews() {
        this.segments = this.lines
            .map((line) => ({
                points: line.points.map(this.toScreen),
                selected: line.id === this.selectedId,
                color: drawingColor(line),
                width: drawingWidth(line),
                extension: { left: isExtended(line, 'left'), right: isExtended(line, 'right') },
            }))
            .filter(({ points: [start, end] }) => start !== null && end !== null);

        if (this.preview === null) {
            this.previewShape = null;
            return;
        }
        const start = this.toScreen(this.preview.start);
        const end = this.preview.end === null ? null : this.toScreen(this.preview.end);
        this.previewShape = start === null ? null : { start, end };
    }

    paneViews() {
        return [this.view];
    }

    draw(target) {
        target.useBitmapCoordinateSpace(({ context, mediaSize, horizontalPixelRatio, verticalPixelRatio }) => {
            const toPixels = ({ x, y }) => [x * horizontalPixelRatio, y * verticalPixelRatio];
            const toLineWidth = (width) => Math.max(1, Math.floor(width * horizontalPixelRatio));

            context.save();

            for (const { points: [start, end], selected, extension, color, width } of this.segments) {
                // Le prolongement se calcule en pixels CSS (largeur du panneau), puis passe en pixels physiques
                const [from, to] = extendSegment(start, end, extension, mediaSize.width);
                context.strokeStyle = color;
                context.lineWidth = toLineWidth(width);
                strokeSegment(context, toPixels(from), toPixels(to));

                // Les poignées restent sur les deux points de la ligne, pas aux bords du panneau
                if (selected) {
                    context.fillStyle = BACKGROUND_COLOR;
                    for (const point of [start, end]) {
                        drawHandle(context, toPixels(point), HANDLE_RADIUS * horizontalPixelRatio);
                    }
                }
            }

            // L'aperçu est dans la couleur d'une nouvelle ligne
            context.strokeStyle = DEFAULT_DRAWING_COLOR;
            context.fillStyle = DEFAULT_DRAWING_COLOR;
            context.lineWidth = toLineWidth(DEFAULT_DRAWING_WIDTH);

            if (this.previewShape !== null) {
                const start = toPixels(this.previewShape.start);
                context.beginPath();
                context.arc(start[0], start[1], START_MARKER_RADIUS * horizontalPixelRatio, 0, 2 * Math.PI);
                context.fill();

                if (this.previewShape.end !== null) {
                    context.setLineDash(PREVIEW_DASH.map((length) => length * horizontalPixelRatio));
                    strokeSegment(context, start, toPixels(this.previewShape.end));
                }
            }

            context.restore();
        });
    }
}

function drawHandle(context, [x, y], radius) {
    context.beginPath();
    context.arc(x, y, radius, 0, 2 * Math.PI);
    context.fill();
    context.stroke();
}

function strokeSegment(context, [startX, startY], [endX, endY]) {
    context.beginPath();
    context.moveTo(startX, startY);
    context.lineTo(endX, endY);
    context.stroke();
}
