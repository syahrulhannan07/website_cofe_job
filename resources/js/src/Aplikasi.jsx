import React from 'react';
import { RouterProvider } from 'react-router-dom';
import ruter from './ruter';
import { PenyediaInteraksi } from './komponen/umum/PenyediaInteraksi';

function Aplikasi() {
    return (
        <PenyediaInteraksi>
            <RouterProvider router={ruter} />
        </PenyediaInteraksi>
    );
}

export default Aplikasi;
