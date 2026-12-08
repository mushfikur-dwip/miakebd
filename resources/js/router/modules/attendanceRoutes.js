// Lazy, like every admin page: this entry is the only part of Attendance that
// reaches the file every shopper downloads, and the page itself is fetched
// only when a staff account opens it.
const AttendanceComponent = () => import("../../components/admin/attendance/AttendanceComponent");

export default [
    {
        path: "/admin/attendance",
        component: AttendanceComponent,
        name: "admin.attendance",
        meta: {
            isFrontend: false,
            auth: true,
            permissionUrl: "attendance",
            breadcrumb: "attendance",
        },
    },
];
