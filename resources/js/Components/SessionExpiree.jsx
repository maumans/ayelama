import { useEffect, useState } from 'react';
import { Button } from '@/Components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { ecouterSessionExpiree } from '@/lib/sessionExpiree';

/** Montée une fois dans `app.jsx`, au-dessus de toutes les pages. Voir `lib/sessionExpiree.js`. */
export default function SessionExpiree() {
    const [ouverte, setOuverte] = useState(false);

    useEffect(() => ecouterSessionExpiree(() => setOuverte(true)), []);

    return (
        <Dialog open={ouverte} onOpenChange={setOuverte}>
            <DialogContent onInteractOutside={(event) => event.preventDefault()}>
                <DialogHeader>
                    <DialogTitle>Votre session a expiré</DialogTitle>
                    <DialogDescription>
                        Rien n'a été enregistré, mais votre saisie est toujours sur cette page. Ne la rechargez pas.
                    </DialogDescription>
                </DialogHeader>
                <ol className="list-decimal space-y-1 pl-5 text-sm text-slate-600">
                    <li>Reconnectez-vous dans le nouvel onglet.</li>
                    <li>Revenez sur cet onglet et fermez cette fenêtre.</li>
                    <li>Enregistrez à nouveau.</li>
                </ol>
                <DialogFooter>
                    <Button variant="outline" onClick={() => setOuverte(false)}>Fermer</Button>
                    <Button asChild>
                        <a href="/login" target="_blank" rel="noopener">Se reconnecter</a>
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
