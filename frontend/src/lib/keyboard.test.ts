import { afterEach, describe, expect, it } from 'vitest'
import { pasangTutupKeyboardSaatKetuk, perluTutupKeyboard } from './keyboard'

function buat(html: string) {
  document.body.innerHTML = html
}

afterEach(() => {
  document.body.innerHTML = ''
})

describe('keyboard', () => {
  it('menutup keyboard saat mengetuk area kosong, tetapi tidak saat mengetuk kolom ketik, tombol atau label', () => {
    buat('<div id="kosong"></div><textarea id="t"></textarea><button id="b"></button><label id="l"><span id="s">x</span></label>')
    const t = document.getElementById('t')!
    t.focus()

    expect(perluTutupKeyboard(document.getElementById('kosong'), t, 0)).toBe(true)
    expect(perluTutupKeyboard(t, t, 0)).toBe(false)
    expect(perluTutupKeyboard(document.getElementById('b'), t, 0)).toBe(false)
    expect(perluTutupKeyboard(document.getElementById('s'), t, 0)).toBe(false)
  })

  it('tidak menutup saat gerakan adalah geser (scroll) atau tidak ada kolom ketik yang aktif', () => {
    buat('<div id="kosong"></div><textarea id="t"></textarea><input id="c" type="checkbox">')
    const t = document.getElementById('t')!
    expect(perluTutupKeyboard(document.getElementById('kosong'), t, 40)).toBe(false)
    expect(perluTutupKeyboard(document.getElementById('kosong'), document.body, 0)).toBe(false)
    expect(perluTutupKeyboard(document.getElementById('kosong'), document.getElementById('c'), 0)).toBe(false)
  })

  it('pendengar ketukan melepas fokus kolom ketik dan dapat dilepas', () => {
    buat('<div id="kosong"></div><textarea id="t"></textarea>')
    const t = document.getElementById('t') as HTMLTextAreaElement
    const lepas = pasangTutupKeyboardSaatKetuk()

    t.focus()
    const kosong = document.getElementById('kosong')!
    kosong.dispatchEvent(new MouseEvent('pointerdown', { bubbles: true, clientX: 5, clientY: 5 }))
    kosong.dispatchEvent(new MouseEvent('pointerup', { bubbles: true, clientX: 6, clientY: 6 }))
    expect(document.activeElement).not.toBe(t)

    lepas()
    t.focus()
    kosong.dispatchEvent(new MouseEvent('pointerdown', { bubbles: true, clientX: 5, clientY: 5 }))
    kosong.dispatchEvent(new MouseEvent('pointerup', { bubbles: true, clientX: 5, clientY: 5 }))
    expect(document.activeElement).toBe(t)
  })
})
