import { screen } from '@testing-library/react-native';
import React from 'react';
import { Chip } from '../src/ui';
import { flatStyle as flat, renderThemed } from './helpers/render';

describe('Chip : prop style', () => {
  it('ajoute les styles de l’appelant à la puce', async () => {
    await renderThemed(<Chip label="Des femmes" selected={false} onPress={jest.fn()} style={{ marginTop: 24 }} />);
    expect(flat(screen.getByRole('checkbox', { name: 'Des femmes' }).props.style).marginTop).toBe(24);
  });

  it('fusionne en dernier : l’appelant l’emporte sur la largeur maximale par défaut', async () => {
    await renderThemed(<Chip label="Des femmes" selected={false} onPress={jest.fn()} style={{ maxWidth: 200 }} />);
    expect(flat(screen.getByRole('checkbox', { name: 'Des femmes' }).props.style).maxWidth).toBe(200);
  });

  it('sans style : la largeur maximale par défaut reste 100 %', async () => {
    await renderThemed(<Chip label="Des femmes" selected={false} onPress={jest.fn()} />);
    expect(flat(screen.getByRole('checkbox', { name: 'Des femmes' }).props.style).maxWidth).toBe('100%');
  });
});
