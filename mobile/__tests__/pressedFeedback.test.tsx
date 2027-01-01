import { act, fireEvent, screen, userEvent } from '@testing-library/react-native';
import React from 'react';
import { space, stateOpacity } from '../src/theme';
import { Banner, ListRow, SwitchRow, VerifiedBadge } from '../src/ui';
import { flatStyle as flat, renderThemed } from './helpers/render';

/** Pose le doigt sur l'élément sans le relâcher : l'état `pressed` de Pressable est alors vrai. */
async function pressIn(element: Parameters<typeof fireEvent>[0]) {
  const event = { nativeEvent: { touches: [], changedTouches: [], timestamp: 0 }, persist: () => undefined };
  await fireEvent(element, 'responderGrant', event);
  await act(async () => {});
}

describe('retour à l’appui : tout contrôle tactile baisse son opacité au doigt posé', () => {
  it('SwitchRow : la ligne prend stateOpacity.pressed, puis revient à 1', async () => {
    await renderThemed(<SwitchRow testID="sw" label="Notifications" value={false} onValueChange={jest.fn()} />);
    const row = screen.getByTestId('sw-row', { includeHiddenElements: true });
    expect(flat(row.props.style).opacity ?? 1).toBe(1);
    await pressIn(row);
    expect(flat(screen.getByTestId('sw-row', { includeHiddenElements: true }).props.style).opacity).toBe(stateOpacity.pressed);
  });

  it('Banner : le bouton d’action prend stateOpacity.pressed', async () => {
    await renderThemed(<Banner variant="error" message="Échec de l’envoi" actionLabel="Réessayer" onAction={jest.fn()} />);
    const action = screen.getByRole('button', { name: 'Réessayer' });
    expect(flat(action.props.style).opacity ?? 1).toBe(1);
    await pressIn(action);
    expect(flat(screen.getByRole('button', { name: 'Réessayer' }).props.style).opacity).toBe(stateOpacity.pressed);
  });

  it('VerifiedBadge : le badge prend stateOpacity.pressed', async () => {
    await renderThemed(<VerifiedBadge label="Profil vérifié" explanation="Explication." hint="Touchez." />);
    const badge = screen.getByRole('button', { name: 'Profil vérifié' });
    expect(flat(badge.props.style).opacity ?? 1).toBe(1);
    await pressIn(badge);
    expect(flat(screen.getByRole('button', { name: 'Profil vérifié' }).props.style).opacity).toBe(stateOpacity.pressed);
  });
});

describe('ListRow : désactivé et style de l’appelant', () => {
  it('désactivé : état accessibilité disabled, opacité du jeton, appui ignoré', async () => {
    const onPress = jest.fn();
    await renderThemed(<ListRow testID="row" label="Langue" onPress={onPress} disabled />);
    const row = screen.getByRole('button', { name: 'Langue' });
    expect(row).toBeDisabled();
    expect(flat(row.props.style).opacity).toBe(stateOpacity.disabled);
    await userEvent.setup().press(row);
    expect(onPress).not.toHaveBeenCalled();
  });

  it('actif : pas d’état disabled, opacité 1, appui transmis', async () => {
    const onPress = jest.fn();
    await renderThemed(<ListRow testID="row" label="Langue" onPress={onPress} />);
    const row = screen.getByRole('button', { name: 'Langue' });
    expect(row).not.toBeDisabled();
    expect(flat(row.props.style).opacity).toBe(1);
    await userEvent.setup().press(row);
    expect(onPress).toHaveBeenCalledTimes(1);
  });

  it('sans style : la marge basse de la carte reste space[2]', async () => {
    await renderThemed(<ListRow testID="row" label="Langue" onPress={jest.fn()} />);
    expect(flat(screen.getByTestId('row').props.style).marginBottom).toBe(space[2]);
  });

  it('style de l’appelant fusionné en dernier : marginBottom 0 remplace la marge par défaut (ligne cliquable)', async () => {
    await renderThemed(<ListRow testID="row" label="Langue" onPress={jest.fn()} style={{ marginBottom: 0 }} />);
    expect(flat(screen.getByTestId('row').props.style).marginBottom).toBe(0);
  });

  it('style de l’appelant fusionné en dernier : aussi sur une ligne statique', async () => {
    await renderThemed(<ListRow testID="row" label="Version" value="1.0" accessibilityLabel="Version 1.0" style={{ marginBottom: 0 }} />);
    expect(flat(screen.getByTestId('row').props.style).marginBottom).toBe(0);
  });
});
