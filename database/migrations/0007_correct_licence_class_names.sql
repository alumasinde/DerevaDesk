-- Brings licence classes seeded before 0007 in line with the Third Schedule of the Traffic
-- (Driving Schools, Driving Instructors and Driving Licences) Rules, Cap. 403. A row changes only
-- while it still holds the old default, so anything a platform admin edited is left alone.
-- New classes (AM, CD, D4, DE, E) are added by the seeder.

UPDATE licence_classes SET name = 'A1 Light motorcycle', description = 'Motorcycles above 50 cc, load up to 60 kg, one passenger. Minimum age 18.'
 WHERE code = 'A1' AND name = 'A1 Moped';

UPDATE licence_classes SET sort_order = 20 WHERE code = 'A1' AND sort_order = 10;

UPDATE licence_classes SET name = 'A2 Motorcycle taxi, courier and three-wheeler', description = 'Motorcycles above 50 cc, load up to 100 kg, one passenger. Covers A1. Minimum age 18.'
 WHERE code = 'A2' AND name = 'A2 Motorcycle';

UPDATE licence_classes SET sort_order = 30 WHERE code = 'A2' AND sort_order = 20;

UPDATE licence_classes SET name = 'A3 Three-wheeler', description = 'Three-wheeled motorcycles, load up to 100 kg, up to 3 passengers. Minimum age 18.'
 WHERE code = 'A3' AND name = 'A3 Motorcycle taxi or courier';

UPDATE licence_classes SET sort_order = 40 WHERE code = 'A3' AND sort_order = 30;

UPDATE licence_classes SET name = 'B1 Light vehicle (automatic)', description = 'Automatic cars up to 3,500 kg, up to 7 passengers. Minimum age 18.'
 WHERE code = 'B1' AND name = 'B1 Light vehicle (automatic)';

UPDATE licence_classes SET sort_order = 50 WHERE code = 'B1' AND sort_order = 40;

UPDATE licence_classes SET name = 'B2 Light vehicle', description = 'Manual or automatic cars and goods vans up to 3,500 kg. Covers B1. Minimum age 18.'
 WHERE code = 'B2' AND name = 'B2 Light vehicle (manual)';

UPDATE licence_classes SET sort_order = 60 WHERE code = 'B2' AND sort_order = 50;

UPDATE licence_classes SET name = 'B3 Professional (taxi)', description = 'Taxicabs up to 3,500 kg, up to 7 passengers. Minimum age 21.'
 WHERE code = 'B3' AND name = 'B3 Professional light vehicle';

UPDATE licence_classes SET sort_order = 70 WHERE code = 'B3' AND sort_order = 60;

UPDATE licence_classes SET name = 'C1 Light truck', description = 'Trucks over 3,500 kg up to 7,500 kg. Minimum age 22, B2 held for 2 years.'
 WHERE code = 'C1' AND name = 'C1 Light truck';

UPDATE licence_classes SET sort_order = 80 WHERE code = 'C1' AND sort_order = 70;

UPDATE licence_classes SET name = 'C Medium truck', description = 'Trucks over 7,500 kg. Minimum age 24, C1 held for 2 years.'
 WHERE code = 'C' AND name = 'C Medium truck';

UPDATE licence_classes SET sort_order = 90 WHERE code = 'C' AND sort_order = 80;

UPDATE licence_classes SET name = 'CE Heavy truck with trailer', description = 'Heavy trucks with a heavy trailer or semi-trailer, articulated vehicles. Minimum age 28, C held for 4 years.'
 WHERE code = 'CE' AND name = 'CE Heavy truck with trailer';

UPDATE licence_classes SET sort_order = 100 WHERE code = 'CE' AND sort_order = 90;

UPDATE licence_classes SET name = 'D1 Van', description = 'Vans with up to 14 passengers. Minimum age 22.'
 WHERE code = 'D1' AND name = 'D1 Van';

UPDATE licence_classes SET sort_order = 120 WHERE code = 'D1' AND sort_order = 100;

UPDATE licence_classes SET name = 'D2 Minibus', description = 'Buses with 14 to 32 passengers. Minimum age 25, D1 held for 3 years.'
 WHERE code = 'D2' AND name = 'D2 Minibus';

UPDATE licence_classes SET sort_order = 130 WHERE code = 'D2' AND sort_order = 110;

UPDATE licence_classes SET name = 'D3 Large bus', description = 'Buses with 33 or more passengers. Minimum age 30, D2 held for 3 years.'
 WHERE code = 'D3' AND name = 'D3 Bus';

UPDATE licence_classes SET sort_order = 140 WHERE code = 'D3' AND sort_order = 120;

UPDATE licence_classes SET name = 'F Drivers with disabilities', description = 'Adapted vehicle the driver is tested in. Minimum age 18, medical and disability certificates.'
 WHERE code = 'F' AND name = 'F Persons with disabilities';

UPDATE licence_classes SET sort_order = 180 WHERE code = 'F' AND sort_order = 130;

UPDATE licence_classes SET name = 'G Plant and equipment', description = 'Industrial, construction and agricultural plant such as forklifts, graders and excavators.'
 WHERE code = 'G' AND name = 'G Industrial and construction';

UPDATE licence_classes SET sort_order = 190 WHERE code = 'G' AND sort_order = 140;
