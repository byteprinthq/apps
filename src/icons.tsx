// Our own flat drawings, one for each template. Plain shapes in the colour of the text around them.
const DRAWINGS: Record<string, string> = {
    // A starling in profile.
    zrzur: 'M3 17l5-3c-1-4 2-8 6-8 2 0 3.400 1 4 2.400L22 9l-3.600 2c0 5-3.400 8-8 8H7l2-2.600L3 17zm12-8.200a1.100 1.100 0 100 2.200 1.100 1.100 0 000-2.200z',
    'zrzur-py': 'M3 17l5-3c-1-4 2-8 6-8 2 0 3.400 1 4 2.400L22 9l-3.600 2c0 5-3.400 8-8 8H7l2-2.600L3 17zm12-8.200a1.100 1.100 0 100 2.200 1.100 1.100 0 000-2.200z',
    // A browser window with two lines.
    express: 'M4 4h16a2 2 0 012 2v12a2 2 0 01-2 2H4a2 2 0 01-2-2V6a2 2 0 012-2zm0 5v9h16V9H4zm2 2h12v2H6zm0 3.500h8v2H6z',
    // A laboratory flask with liquid.
    flask: 'M8 2h8v2h-1v5.200l5.600 9.400A2.300 2.300 0 0118.600 22H5.400a2.300 2.300 0 01-2-3.400L9 9.200V4H8V2zm3 2v5.800L8.800 13.500h6.400L13 9.800V4h-2z',
    // Two sheets, one in front of the other.
    static: 'M8 2h8l5 5v10a2 2 0 01-2 2H8a2 2 0 01-2-2V4a2 2 0 012-2zm7 1.500V8h4.500zM3 7h1.500v13.500H16V22H5a2 2 0 01-2-2V7z',
};

export function StarterIcon({ name }: { name: string }) {
    return (
        <svg className='appsx-starter-icon' viewBox='0 0 24 24' aria-hidden='true' focusable='false'>
            <path fill='currentColor' fillRule='evenodd' d={DRAWINGS[name]} />
        </svg>
    );
}
