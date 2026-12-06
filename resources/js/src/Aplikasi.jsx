import React, { Suspense } from 'react';
import { RouterProvider } from 'react-router-dom';
import ruter from './ruter';
import { PenyediaInteraksi } from './komponen/umum/PenyediaInteraksi';

function Aplikasi() {
    return (
        <Suspense fallback={null}>
            <PenyediaInteraksi>
                <RouterProvider router={ruter} />
            </PenyediaInteraksi>
        </Suspense>
    );
}

export default Aplikasi;
